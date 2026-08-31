# Pipeline hooks

The word "events" was covering two mechanisms that are not the same thing. Separating them
resolves an apparent contradiction in `priorities.md` — that the event contract cannot be designed
until P2, while plugins obviously need somewhere to attach from the first endpoint.

## Two mechanisms, not one

| | **Notification events** | **Pipeline hooks** |
|---|---|---|
| Tense | Past — *it happened* | Present — *it is happening* |
| Timing | Fire-and-forget, may be async | Synchronous, inline in the request |
| Listener may change the outcome | **No** | **Yes — that is the point** |
| Failure of a listener | Must not fail the request | May fail the request |
| Consumers | Outsiders: e-mail marketing and recommendation services, webhooks | Us: plugins altering behaviour |
| Example | `order.placed`, `cart.abandoned` | "narrow this query", "add a field to this response" |
| Needs Order | **Yes** → P2 | **No** → P0 |

Conflating them produces the worst of both: a bus whose listeners can silently break requests, or
hooks that cannot actually change anything and are therefore useless for extension.

**Both are needed. Only the second is needed now.** A bare product-list endpoint already runs a
full request pipeline; it just has no lifecycle to report.

## The pipeline

Four stages, each with a hook. This is the request as it already exists for `GET /products` —
naming the stages is what makes it extensible, not adding machinery to it.

```
 request
    │
    ├─▶ 1. RESOLVE     what is being asked for
    │                  criteria: filters, sort, pagination, locale, currency
    │                  hook: add/rewrite/reject criteria
    │
    ├─▶ 2. BUILD       how it will be fetched
    │                  a query object, not yet executed
    │                  hook: add conditions, joins, ordering
    │
    ├─▶ 3. FETCH       what came back
    │                  the result set
    │                  hook: filter, enrich, reorder, annotate
    │
    └─▶ 4. RENDER      what will be sent
                       the response payload, before serialisation
                       hook: add/remove/reshape fields — never whole resources
 response
```

Each stage takes a mutable object, lets listeners modify it, and passes it on. The stages are
deliberately coarse — four places to hook, not forty.

### Why these four

They are the points where a plugin has something distinct to say, and where the data has a shape
worth handing over:

- **Resolve** — before anything is fetched. A B2B plugin restricting a customer group to part of
  the catalogue belongs here: cheapest place to narrow, and it cannot be bypassed downstream.
- **Build** — the query exists but has not run. Adding a condition here is one query; doing the
  same work at Fetch means over-fetching and filtering in PHP.
- **Fetch** — results exist. Enrichment that needs a second source (stock from elsewhere, a
  computed price) goes here because it needs the identities that only exist after the query ran.
- **Render** — shape of the output, independent of where the data came from. A plugin adding a
  field to the JSON should not have to know whether it came from the database.

The Resolve/Build split is the one worth defending. They look adjacent but differ in *vocabulary*:
Resolve speaks the API's language (`?brand=acme`), Build speaks the persistence layer's. Keeping
them apart is what lets a plugin add an API filter without knowing the schema — and lets the
persistence layer change without breaking every plugin.

## Design constraints

**Stage objects are mutable; the pipeline is not.** Listeners change the criteria, the query, the
results, the payload. They do not add stages, reorder them, or skip them. Extensibility lives in
what flows through, not in the shape of the flow.

**No Doctrine anywhere in the pipeline — not even in Build.** The original rule here was "Build is
the only stage that names a query builder"; reading Sylius showed that is still too loose. Its
`ProductRepositoryInterface` declares `createListQueryBuilder(): QueryBuilder`, so the interface
imports Doctrine and can only ever be backed by Doctrine — which is why its Elasticsearch plugin had
to *replace* the layer instead of implementing it.

Build listeners mutate a storage-agnostic `Criteria` object naming **fields, not columns**.
Translating that into DQL or OpenSearch DSL happens inside the data source, behind the seam. See
[data-sources.md](data-sources.md).

**Ordering is relative, not numeric.** Listeners declare `after:` / `before:` against named
listeners and the order is derived by topological sort at compile time — see
[listener-ordering.md](listener-ordering.md). Symfony's `priority: 15` encodes an ordering as a
coordinate: the number means nothing alone, collisions are silent, and the actual intent ("after
the visibility filter") is discarded. Unordered listeners are how WooCommerce's hook system becomes
unpredictable (`core-survey.md`); *arbitrarily* ordered ones are only better at hiding it.

**Worker mode makes listener state dangerous.** The README's worker-mode constraint applies with
full force: the kernel is resident, so a listener holding per-request state in a property or a
static leaks it into the next request. The survey already flagged this — *trusted does not mean
careful*. Stage objects must carry the state; listeners must be stateless.

**A hook that can reject must say why.** A Resolve listener refusing a criterion has to produce a
proper API error, not an empty result — otherwise "you may not filter by that" is indistinguishable
from "nothing matched".

**Render may reshape each resource; it may not change the page's membership.** A hook there can
replace every DTO, add a field, reorder nothing and rewrite everything — but the page it hands back
must hold the same number of resources it was given. Adding or removing one throws
`RenderChangedPageMembership`, naming the hook.

The reason is that `next`, `total` and `totalIsExact` are all computed *before* Render runs, from
what the source matched. `next` in particular is a keyset cursor encoded from the **last matched
row**, so a hook that drops an item does not merely make the page short: the client follows the
cursor from a row it was never shown, and the removed products are skipped with nothing to indicate
anything was withheld. That is precisely the failure this API refuses elsewhere — `?limit=5000` is
rejected rather than quietly clamped, because silently returning fewer rows than the client's paging
logic assumes is how a client never finds out.

**Narrowing therefore belongs at Resolve or Build**, which is where `Criteria` is the seam and where
the source still computes the cursor and the total against the set the client will actually see. The
two motivating cases both fit there: a visibility rule hiding a product from a customer group, and a
price rule dropping what came back unusable. Both are projection-backed, so both are expressible as
criteria — and expressing them there is what keeps paging correct by construction rather than by a
hook author remembering.

The cost is real and accepted: it is a restriction on a documented extension point, and a rule that
can only be discovered by hitting it. Hence the exception names the hook and says where to move the
logic, and `PipelineStage::Render` carries the same sentence — a plugin author reads the enum, not
this file.

**It is on in dev and test, off in production, and `AJAJAJ_GUARD_PAGE_MEMBERSHIP` decides it
everywhere.** The check can only fail because of a bug in a plugin, so it belongs where that plugin
is being written rather than on every production read — the same reasoning that compiles `assert()`
out of the prod image. The decision is taken once per stage rather than per hook, so a production
request skips the wrapper entirely instead of paying a branch for each hook on the read path.

The variable is read in *every* environment, so "is the guard on here?" is answered the same way
everywhere rather than depending on which environment is asking. Only the meaning of an **unset**
variable changes per environment: on in dev and test, off in production. So `=1` turns it on in
production — a hook that misbehaves only under production data is exactly when a refusal naming the
culprit is worth more than the microseconds — and `=0` turns it off in dev while profiling, which
an environment-hardwired value could not.

Turning it off in **test** is honest rather than dangerous: the three tests that assert a refusal
fail outright instead of passing vacuously, so a suite that has stopped checking says so.

Mechanically the variable names a fallback *parameter* rather than a literal, since `default:` takes
a parameter name. That indirection is what lets every environment read one variable while
disagreeing about its default. An unset variable is never a fatal — a deployment that has not heard
of the switch has to keep serving.

The variable is forwarded in `compose.prod.yaml`, which is what makes the promise true rather than
merely written down — Compose does not pass a host variable into a container unless it is named
there, so an operator following this paragraph would otherwise set the variable, restart, and see
nothing change.

Both paths are tested. An untested branch is how a performance switch quietly becomes a
correctness one, and the off path is the one production actually runs.

**The guard covers the hook seam, not every way a page can shrink.** It compares what a hook
returned against what that hook was handed — and what Render is handed may already be shorter than
what the source matched, because `loadInMatchedOrder()` deliberately skips a matched identifier with
no row (an OpenSearch index can name a product deleted a moment ago, and one stale id should cost
that row rather than the page). That pre-Render drop produces the same cursor-and-total mismatch,
and is accepted for a different reason: it is core's own considered trade-off against a stale index,
not an extension point a plugin can reach. Enforcing it would mean deciding what to do when the
source and the database disagree, which is a separate question.

**Only cardinality is enforced, and only at Render.** The check is a count, so a hook that swaps one
product for another passes it. Catching that needs a stable identity on the DTO, which
`ProductResource` does not publish — it carries the merchant code, not the UUID the cursor is keyed
on — so the guard would have to invent one. The count catches every case that has come up and the
whole class of accidental narrowing; a swap is a deliberate act that no plausible hook performs, and
tightening it later is additive. The earlier stages are unguarded because changing what the page will
contain is exactly their purpose.

## What this settles, and what it does not

**Settles:** plugins have somewhere to attach in P0, and the four attachment points are known.
`priorities.md` P0 item 2 — API conventions — should therefore be understood to include the
pipeline shape, since every endpoint is built on it.

**Does not settle:** how plugins *register* to these hooks, which is the unresolved runtime-
activation question from `core-survey.md`. That is orthogonal — the stages are the same whether
registration is compile-time or runtime. Worth noting the sequencing: **the pipeline can be
designed and built before that question is answered**, and doing so gives the plugin spike
something concrete to attach to rather than being purely hypothetical.

Also unsettled: whether write operations (product create/update) get the same four stages or a
different shape. They plausibly want validate/persist/react rather than resolve/build/fetch/render.
Not decided here — P0 is read-heavy and the write pipeline can follow the shape of real use.

## Gaps found by reading other cores

From [core-code-study.md](core-code-study.md). The four stages and the two-mechanism split survived
the comparison; these did not come up until real implementations were read.

**There is no error stage, and there should be.** Shopware's newest extension abstraction has three
phases — `.pre`, `.post` and **`.error`** — where an error listener may supply a fallback result and
swallow the exception. Our pipeline has no failure hook, so when Fetch throws, a plugin cannot serve
a cached or degraded result. Either add the stage or record explicitly that pipeline failures are
unrecoverable. It should be a decision rather than an omission.

**There is no short-circuit.** Shopware lets a listener set a result and stop propagation, skipping
the core operation entirely — a cache hit, or a product sourced from an external PIM. Our Build
stage as described cannot skip Fetch. Worth adding, and it interacts with the error stage: both are
"a listener supplies the result instead of the core".

**Transaction boundaries are undecided.** Do listeners run inside the database transaction? Inside,
a slow listener holds locks; outside, it cannot see uncommitted data. The answer may differ per
stage, and notification events in particular must fire **after commit** — otherwise we webhook an
order that is then rolled back. Vendure documents the adjacent failure: a listener holding an
`EntityManager` across a completing transaction throws `QueryRunnerAlreadyReleased`.

**Notification listeners must be structurally unable to mutate.** The rule alone will be broken on
day one. WooCommerce enforces its split by giving `do_action` no return value; Spree enforces it by
**serialising the payload** and reconstructing it in the subscriber. Ours should receive an immutable
or serialised DTO, never the live entity — and the notification bus should *decorate* the pipeline
with an explicit allowlist of publishable events, as Shopware's webhook dispatcher does, rather than
being a parallel API plugin authors choose between.

**A latency budget is cheap now.** Vendure warns when a blocking handler exceeds 100 ms. With
mutation allowed inline at four stages, one slow listener degrades every request; per-listener
timing is hard to retrofit once plugins exist.

**Stateful listeners need `kernel.reset`.** Shopware tags ~50 services with it, decorators included,
because it assumes long-running workers. Under FrankenPHP worker mode, ours need the same — this is
the concrete form of the "listeners must be stateless" rule above.

## Open question worth resolving early

**Is `Fetch` one stage or two?** Enriching results from a second source and *filtering* results
after the query are different acts with different costs — filtering post-query means the pagination
count is already wrong. It may be that filtering is simply not allowed at Fetch, and belongs at
Resolve or Build where it can be counted correctly. Worth settling when the first real listener
exists rather than in the abstract.
