# Determinism and activation

Two decisions about how listeners behave at runtime, taken together because they interact: **what a
listener must declare about its own determinism**, and **how a listener is switched on or off without
rebuilding the container**.

Both refine [pipeline-hooks.md](pipeline-hooks.md) and [listener-ordering.md](listener-ordering.md).

## Compile the whole graph, gate it at runtime

`listener-ordering.md` left a problem open: resolving order at container-compile time seemed to
conflict with the README's requirement that plugins be toggleable on a running shop.

**It does not, because ordering and activation are independent axes.**

- **Compile time** — every listener from every plugin, whether or not it is currently enabled, is
  collected, topologically sorted, checked for cycles, and the resulting sequence is **frozen**.
- **Runtime** — a small register answers one question per listener: *is your plugin active?*
  Inactive listeners are skipped. The order of the rest does not change.

What this buys, and why it is better than sorting the active set at boot:

**Order is stable under activation.** If the sort ran over only the *active* listeners, enabling
plugin B could change the relative order of A and C — a plugin toggle causing a behaviour change in
two unrelated plugins. Freezing the sequence means activation only ever *removes* elements from a
fixed order.

**Cycles and typos still fail the build**, because the whole graph is present when the sort runs.
That is exactly what Vendure loses by resolving at registration: with a partial set, some cycles are
invisible until the right combination of plugins is enabled.

**No container rebuild to toggle a plugin** — the runtime-activation requirement, met without a
runtime sort. The register is a lookup, not a graph algorithm.

### `after` is ordering, `requires` is dependency

A distinction that will otherwise be discovered by accident. If a listener declares
`after: 'b2b.visibility_filter'` and the B2B plugin is **disabled**:

- **`after`** — a pure ordering constraint. The listener still runs; there is simply nothing to run
  after. This is the default and the common case.
- **`requires`** — a dependency. The listener does *not* run when its target is inactive.

The two look identical in a config file and mean opposite things when the target is off. Both are
needed; they must be spelled differently.

## Declared determinism

The goal: **decide whether a response is cacheable before running the pipeline**, not after.

### Why observed cacheability is not enough

Shopware's established model collects cache tags *while* the request runs and decides afterwards
what may be stored. It works, but it cannot answer the question up front — by the time you know the
response was cacheable, you have already paid for computing it.

Two things make that worse for us. Under **worker mode** the kernel is resident, so a listener that
quietly depends on request state is both easy to write and hard to notice. And with **mutation
allowed at four pipeline stages**, a single non-deterministic listener anywhere makes the whole
response uncacheable — silently.

Notably, Shopware is moving the same way: its cache-state flags are deprecated in favour of cache
keys, and its newest code resolves which rules are cache-relevant *before* execution so the key can
be computed up front. Declared, not observed.

### What a listener declares

Every listener states what its output depends on:

```php
#[AsPipelineListener(
    stage: Stage::Resolve,
    name: 'b2b.visibility_filter',
    after: 'core.criteria_defaults',
    dependsOn: [Dependency::CustomerGroup],
)]
```

Roughly three kinds of declaration:

- **`Dependency::None`** — pure. Same input, same output, forever. Cacheable for everyone.
- **A set of named dimensions** — `CustomerGroup`, `Currency`, `Locale`, `Channel`. Deterministic
  *given* those, so they become part of the cache key. This is the common case and the useful one:
  the B2B visibility filter is perfectly deterministic once you know the customer group.
- **`Dependency::Volatile`** — depends on time, randomness, a live external call, or per-customer
  state that is not a declared dimension. Makes the response uncacheable, and says so before running.

The cacheability of a response is then the **union of its active listeners' declarations**, computed
from the frozen order and the activation register — before the first listener executes.

### The declaration must be disbelievable

A declaration is a claim, and claims are wrong. `Dependency::None` on a listener that reads the clock
produces a cache poisoned with one customer's data — the worst failure mode in the system, because it
is invisible and it leaks.

So the mechanism needs teeth, and this is the part to get right early:

- **In dev and test, verify rather than trust.** Run a listener declaring `None` twice with identical
  input and compare output. Cheap, catches the honest mistakes.
- **Make the common violations structurally impossible.** A listener declaring `None` should not be
  able to reach the clock, the RNG, the session or the current customer. Injecting a `ClockInterface`
  is already the project convention; a pure listener simply is not given one. This is the same lesson
  as WooCommerce's `do_action` having no return value — enforcement beats documentation.
- **Fail loudly on the impossible combination.** A listener declaring `None` that receives a
  request-scoped service is a build error, not a runtime surprise.

### What this does not solve

**Purity of the listener is not freshness of the data.** A listener can be perfectly deterministic
and still return a response that must be invalidated when a product's price changes. Determinism
decides *whether* a response may be cached and *what the key is*; invalidation is a separate
mechanism (tags, or the OpenSearch `indexed_at` watermark from `core-code-study.md`). Conflating the
two would be easy and wrong.

**The dimension list is a guess today.** `CustomerGroup`, `Currency`, `Locale`, `Channel` come from
the audit — Velkoobchod group pricing, three currencies live, PL/DE later. It will need extending,
and extending it is a breaking change for every listener that declared a dependency set. Worth
keeping the list short and adding deliberately.

## Open

- **Where does the cache live** — HTTP-level (a reverse proxy in front), application-level (Valkey),
  or both? Declared determinism produces a cache *key*; it does not choose the store.
- **Does a `Volatile` listener poison the whole response, or only its own stage?** Per-stage caching
  would let a volatile Render listener sit above a cached Fetch. More useful, more complex — and it
  only pays off if volatile listeners turn out to be common. Revisit with a real one in hand.
- **How is the activation register itself cached?** It is read on every request, so it cannot be a
  database round trip per listener. Valkey with an in-process cache, invalidated on plugin toggle, is
  the obvious shape — but under worker mode "in-process cache" means "state that outlives the
  request", which is precisely what the pipeline rules forbid elsewhere. It needs an explicit reset
  hook (`kernel.reset`, as Shopware tags ~50 services).
