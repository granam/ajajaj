# Projection: getting resolved values to the engine that filters

`CLAUDE.md` settles that **a source may filter and sort only on values a resolver produced**, never
on the stored column. That rule is right and it leaves a hole: nothing gets resolved values to the
engine that filters. Filtering by availability and by price both stop at the same sentence —
"materialise the resolved value" — without saying what does the materialising.

This document is that mechanism, and the decisions it rests on.

## The division, and the thing it must not become

```
PriceResolver / AvailabilityResolver   produce a value for (subject, context)   ← authority
                    ↓ read by
ProjectionWriter                       walks the catalogue, asks, writes
                    ↓ feeds
ProductSource implementation           filters and sorts on what it was fed     ← engine's business
```

**The tempting move is to have the resolver hand the source something queryable** — a DQL fragment,
a criteria object, a "connector". That is the leak to avoid, and it is worth naming precisely
because it looks like the efficient design. A resolver producing a query fragment must know which
engine is asking: DQL for Doctrine, a range query for OpenSearch, a sorted-set command for Redis.
It is the failure [data-sources.md](data-sources.md) cites in Sylius, whose
`createListQueryBuilder(): QueryBuilder` nothing but Doctrine can satisfy — pushing it into
`PriceResolver` moves the leak rather than removing it.

It also breaks the seam's purpose. A plugin resolving price from a supplier API can produce a
*value*; it cannot produce a `WHERE` clause. The resolver keeps exactly the role it already has, and
a projector is simply its second consumer — the first being the presenter, which takes the same
`ResolvedPrice` and renders it.

## The projection is fed, not shared

The question the design turns on: is a projection **one table every source reads**, or **an
interface each source implements to be fed**?

**It is a contract for being fed.** `ProjectionWriter` is the interface; `DoctrineProjectionWriter`
happens to write rows a `DoctrineProductSource` can join to. An OpenSearch source would rather
receive documents to index than read someone else's table, and a Redis one wants sorted-set members
— neither can be served by "read this table", and a shared table would make each of them read
PostgreSQL to answer a query it is meant to answer without it.

So the projection's *storage* belongs to the source that filters, and only the **projected value
plus its coordinates** crosses the seam. That is the whole payload:

```php
new ProjectedValue(
    subject: ProjectionSubject::variant($variantId, $productId),
    field: 'price.gross',
    coordinates: $coordinates,   // currency=CZK, customerGroup=…
    value: 47000,
);
```

Nothing about SQL, Doctrine, an index or a key format appears in it. A writer is free to store one
row per value, one document per variant, or a sorted set per coordinate — the contract is what it
was told, not where it put it.

## Provenance is structural, not commented

A projected value may perfectly well live in a column, provided nothing but the projector writes it.
The rule asks whether a value is the resolver's *answer* or the resolver's *input*, not which table
it sits in.

**But a column beside its own input makes the distinction invisible.** If `price_amount` (input) and
a projected resolved price sat side by side on `product_variant`, someone will eventually filter the
wrong one, and the rule forbidding it would live only in a comment.

So the P0 projection is **its own table, `product_projection`**, holding nothing but projected
values. Three properties fall out of that, and the third is the one worth the table:

- The projector is the only writer, and that is checkable — `grep` for the table name rather than
  reasoning about a column's meaning.
- Adding a dimension is a row, not a column: the multi-dimensional version is a schema change to
  nothing at all.
- **A filter cannot accidentally reach an input.** `DoctrineProductSource` joins to
  `product_projection` and the input columns are not on it; filtering the stored price is not a
  mistake you can make quietly, it is a query that does not compile.

### Dimensions as rows, not columns

The shape is Medusa's, which was the only design in the six-core survey where adding a dimension
needs no schema change: its `PriceRule` is `(attribute: text, value: text, …)`, so renaming a
dimension is an `UPDATE` of string values. Contrast Shopware's `rule<id>.currency<id>` JSON nesting,
which is precisely what forces its `max_rule_prices` cap to exist at all.

Ours is `(subject_id, field, coordinates, numeric_value | text_value)`, where `coordinates` is a
canonical serialisation of the context dimensions that varied the value. One currency and no groups
today means one row per variant per field; the eventual `PriceContext` product means more rows and
**no migration**.

## The transpose: one subject across many contexts

`PriceResolver::resolveMany(iterable $variants, PriceContext $context)` resolves **many variants for
one context**. A projector needs the transpose — **one variant across many contexts** — because that
is what fills a projection. Looping contexts around `resolveMany` is N×M calls into something that
may be an HTTP request per call.

**No core surveyed publishes this**, and each built a worse thing in its absence: Vendure a
`MutableRequestContext` subclass existing only so one context object can be mutated per channel
(with a unit test pinning a tax-zone bug it caused); Shopware bypassing its own pricing API entirely
to hand-roll the cross-product in raw DBAL; Sylius a channel `foreach` hidden inside a `final` class;
Medusa a fan-out carrying a literal `TODO: to be discussed, support batch calculation`. Its absence
is *consistently* expensive, which turns "we should design the transpose" from an assertion into a
conclusion.

### It is a separate interface, not a third method

Three options were open: a third method on `PriceResolver`; a separate narrower interface a resolver
*may* implement; or an enumeration the projector drives.

**Separate interface.** Putting `resolveAcross()` on `PriceResolver` makes every implementation
answer it, including the supplier-API plugin whose whole difficulty is that it has no way to batch —
so it would implement the transpose as the naive loop, and the interface would promise an efficiency
that is not there. As a separate interface, an implementation that *can* do it says so, the
projector asks, and one that cannot is driven by the fallback loop with nobody misled.

That is the same shape as `FacetedSource` in [data-sources.md](data-sources.md), for the same stated
reason: a capability an implementation may satisfy badly should be a separate interface it fails to
provide, rather than one it provides wrongly.

### The two axes answer a missing subject differently, and the rule is *coordinates*

`resolveAcross()` may omit a key; `resolveMany()` may not. That looks inconsistent and is not — the
difference is whether the absence names anything.

**`resolveAcross()` varies the context**, so a missing key says *"this variant has no price in this
currency"*. That is an ordinary fact about a real coordinate, and the projection stores it precisely
by having no row there — which is what makes a price filter exclude an unpriced variant rather than
match it at zero. Asking for every currency necessarily asks for currencies a variant is not priced
in, so absence is the expected answer, not a fault.

**`resolveMany()` varies the subject at one fixed context**, so a missing key names no coordinate at
all. It cannot be distinguished from a resolver that simply dropped a variant, and there is nothing
for a caller to record: not a row that is deliberately absent, but an answer that never arrived. So
every variant handed in must be answered, and both consumers — `ResolvingProjector` and
`TranslatingProductPresenter` — refuse a short result with a `LogicException` naming the resolver
class and the variant, rather than reading a property on null.

The rule generalises past pricing: **absence is only meaningful where there is a coordinate for it
to be absent at.** `AvailabilityResolver` makes that concrete from the other direction — it has no
context object today, every variant is either sellable or not, and `Availability` deliberately has
no "unknown" case. There is nowhere for an availability answer to be absent, which is why its batch
contract is total without needing an argument.

Getting this wrong is cheap and silent, which is why it is written down. A resolver author reading
`ContextFanOut` — which tolerates *both* spellings on the context axis, and documents omission as
the bulk idiom there — could reasonably spell the subject axis the same way. The two P0
implementations answer for every variant, so nothing would fail until a plugin shipped.

```php
interface ResolvesAcrossContexts
{
    /** @param list<PriceContext> $contexts */
    public function resolveAcross(ProductVariant $variant, array $contexts): iterable;
}
```

**`AvailabilityResolver` has no context object at all**, which is fine for a flag and will not be
once stock is per-location. So the projector does not assume a context-free subject: availability is
projected under an empty coordinate set today, and gains coordinates the same way price does, with
no change to the projection contract.

## Do NOT materialise the time window — evaluate the instant in the read predicate

**This is the single most useful result of the core survey, and it reverses the obvious design.**
The intuitive move is to re-project when a validity window opens or closes, enqueueing a delayed job
at each boundary. Three cores do the opposite and need **zero jobs and zero invalidation** for the
window:

- **Medusa** — `now()` on both resolution branches, with a partial index on
  `(id, status, starts_at, ends_at)`.
- **Shopware** — validity is `DateRangeRule::match()` against a live clock;
  `CheapestPriceUpdater::buildAccessor()` writes **every** rule's price simultaneously and
  `fetchPrices()` has no date predicate at all. The projection is genuinely time-invariant.
- **Spree** — `scope :current` is a live SQL predicate, with an index created specifically to serve
  it.

The two cores that instead materialise a window's *outcome* both had to build re-materialisation
machinery, and both have an unguarded interval where the stored answer is wrong. Saleor runs a Celery
beat sweep (whose scheduler, contrary to a widely-repeated reading, does *not* sleep until the next
boundary — `min(next_boundary - now, initial_timedelta)` with a never-overridden 60s default means a
boundary can only *shorten* a sleep). Sylius stamps `CatalogPromotionCreated`/`Ended` with a
Messenger `DelayStamp` computed from the promotion's own dates, genuinely re-materialising
`ChannelPricing` — but `ChannelPricing` carries **no validity timestamp**, so a read-time guard is
structurally impossible, and with no cron backstop a lost message is never repaired.

So: **a projection row carries its own validity window, and the read predicate filters on it.** The
projector writes every window's value at once, exactly as Shopware does, and never needs to run again
because time passed.

⚠️ **Adopt *where* they evaluate, not *how* they get the instant.** All three put the clock inside
the database — Medusa emits `knex.fn.now()`, Spree compares against `Time.current`. This project does
not: every instant comes from `Psr\Clock\ClockInterface` and reaches a query as a **bound parameter**.
Otherwise a frozen clock in a test cannot reach the predicate, `PriceContext::$at` (already carried
for previews and backdated invoices) is silently overridden, and two queries in one worker-mode
request can observe two different database instants.

P0 has no validity windows, so `valid_from` and `valid_until` are null on every row — but the
columns and the predicate exist from the start, because retrofitting them means revisiting every
query that reads the projection.

## Invalidation: the triggers, enumerated

With the window out of the projection, what remains are ordinary writes. The complete P0 list:

| Trigger | Effect |
|---|---|
| A variant's price changes | Re-project that variant |
| A variant's availability flag changes | Re-project that variant |
| A variant is created | Project it |
| A variant is deleted | Drop its rows (cascade) |
| A resolver implementation is replaced | Re-project everything — a deployment step, not a runtime one |

Notably **absent**: anything time-driven. That absence is the whole payoff of the section above.

Later dimensions add triggers that are *not* per-variant — a price-list edit, a customer-group
reassignment, a VAT-rate change — and those are the ones that need a queue, because they touch
arbitrarily many variants. P0 does not, so P0 re-projects synchronously in the same transaction as
the write that caused it. That is not a shortcut to undo later: an incremental batched projector is
a different implementation of the same interface, which is what makes it a later problem rather than
a design debt.

## The staleness contract

**No surveyed vendor documents a field-level staleness contract in writing.** The comfortable framing
— "a stale projection may get ordering wrong, never a displayed price" — was an inference, and
Shopware's own price-filter slider refutes it. So this contract is ours, written here rather than
adopted:

> A stale projection may return the **wrong set of products** and the **wrong order**. It may never
> be the origin of a **number a client sees**.

The two halves are enforced differently, and only the second is absolute:

- Wrong set and order are *acceptable* because the alternative is worse: refusing to answer until a
  projection is provably current means the catalogue goes down when a projector does. A product
  whose price changed a second ago may appear in the wrong band for that second.
- **Never a displayed number** is enforced structurally: `ProductSource::matching()` returns
  identifiers, and every value a client is shown comes from the resolver, freshly, at render time.

### Identifiers alone are not sufficient — the aggregation hole

Returning ids prevents a stale *row* being shown. It does nothing about a stale *number* computed
inside the engine, and that is where Shopware fails: `PriceListingFilterHandler` registers a
`StatsAggregation` over `product.cheapestPrice`, hydrated from the index as raw numbers and rendered
directly as the price-filter slider bounds. **An aggregation over a projected field is a displayed
value too.**

So the rule is stated about what the client renders, not about what `matching()` returns: nothing
derived from a projection may become a number in a response body. When price-band facet counts
arrive, a *count* is a fact about the result set rather than about a price, and is permitted; a
derived *bound* — the minimum or maximum price in a band — is not, and must be resolved rather than
aggregated.

Vendure is the counter-example to avoid: `SearchResult.price` comes straight from `si_price` in all
three of its search strategies, with no field resolver behind the GraphQL scalar. Saleor's checkout
is worse — `CheckoutLineInfo.variant_discounted_price` returns the materialised column whenever
non-null, falling back to live computation **only on absence, never on staleness**, on the
money-taking path.

### A dirty bit that gates only writes is half a contract

Saleor's `discounted_price_dirty` plus a 30-second self-chaining beat task is the only genuine
enforced staleness contract found in the survey, and its weakness is the lesson: **nothing gates the
read.** The flag appears nowhere in `saleor/graphql/` outside tests, so a request landing inside the
recalculation window gets a stale price with no signal.

We do not need the flag, because P0 projects synchronously. When async projection arrives, the flag
must gate *something a client can observe* — or it is bookkeeping that makes staleness feel handled
without handling it.

## A cap must raise, or apply to both paths

Shopware's `CheapestPriceAccessorBuilder` caps at `dal.max_rule_prices` (default 100) with an
`array_slice` and a `logger->warning()`, then continues. Past the cap the listing sorts over the
first 100 rules while the product page resolves over all of them — from identical complete stored
data, with an unguaranteed slice order and no test covering the branch.

**So a cap on projection fan-out either raises or is enforced identically on the filter and the
display path — never a log line and a different answer.** P0 has no cap because the fan-out is one
row per variant per field. When the coordinate product grows, the cap that appears must be a refusal.

## What P0 ships

The thin implementation, for the same reason `FlagAvailabilityResolver` exists: **the interface is
not proven until something implements it.** And the binding constraint is simpler than proving a
seam — the filter has to *work* in P0. `?availability=in_stock` must return correct results while the
flag resolver is the implementation, and the rule forbids reading the column, so something must put
the resolved value where the source can read it. However thin, that is a projector.

What makes this acceptable rather than premature is that the expensive half is not P0's:

| | P0 | Later |
|---|---|---|
| Projection rows | one per variant per field — one currency, no groups, no windows | the `PriceContext` product |
| Invalidation | re-project the variant when it changes, synchronously | queue, workers, incremental batches |
| Storage | a table the Doctrine source joins | fed to an index / cache / service |
| Writer | walk, ask the resolver, write | incremental, batched, resumable |

## Consequences worth accepting deliberately

**A projected value can be absent.** A variant whose currency is not priced raises
`PriceNotAvailable` rather than resolving, so no row is written for that coordinate — and a filter
on it correctly excludes the product rather than matching it at zero. Absence is the honest
representation of "this resolver has nothing to say", and it is why the projection is not
`NOT NULL`-per-variant.

**Projection is a write-path cost.** Every variant write now also resolves and writes rows. At P0's
one-row-per-field that is negligible; it stops being negligible at the same moment the coordinate
product does, which is the moment the async implementation is needed. The interface does not change.

**Two writers will disagree.** Whatever feeds a Doctrine table and whatever feeds an OpenSearch index
must produce the same answers from the same resolver, and they will differ first on rounding or on
coordinate canonicalisation. Worth a shared conformance suite — the same subject, the same contexts,
the same expected values — rather than discovering it from a customer.
