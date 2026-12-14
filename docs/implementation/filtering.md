# Filtering on resolved values

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing a filter, a sort, a resolver or a projection.**

## Filtering is on resolved values, never on stored ones

**A source may filter and sort only on values a resolver produced.** `variant.price.amount` is
an input to `PriceResolver`, and `variant.available` an input to `AvailabilityResolver` —
neither is the answer. A `WHERE` against either is correct only for as long as the P0
implementation happens to be a passthrough, and wrong silently afterwards: the listing would
filter on the stored number while the product page renders the resolved one, so a catalogue
filtered to "under 500" shows products priced at 700 for that customer group.

The consequence is that resolved values must be **materialised** for whatever engine filters —
written from the resolver's answer, not copied from the column — and kept current when their
inputs change. That invalidation is the real cost, and it is why "just add a column to
`FILTERABLE`" is never the answer for a resolved field.

**The mechanism is a projector, and it is [docs/projection.md](../projection.md).** A
resolver produces a value, a `Projector` walks and writes, a `ProjectionWriter` stores it for
the engine that filters. What must *not* happen is the tempting shortcut of having the
resolver hand the source something queryable — a fragment, a criteria object, a "connector" —
which is the same leak as Sylius's `createListQueryBuilder(): QueryBuilder` one layer down: a
plugin pricing from a supplier API can produce a *value* and can never produce a `WHERE`
clause.

Four consequences of that document worth knowing without reading it:

- **A projection is fed, not shared.** Storage belongs to whatever filters, so an OpenSearch
  source is handed documents rather than made to read PostgreSQL. Only the value plus its
  coordinates crosses the seam.
- **A validity window is carried on the row and evaluated in the read predicate**, never
  projected away. So nothing re-runs because time passed — the reverse of the obvious design,
  and the survey's most useful result. The instant is bound as a parameter, per the clock rule
  in [clock.md](clock.md).
- **The staleness contract**: a stale projection may return the wrong set and the wrong order;
  it may never be the origin of a number a client sees. Identifiers alone do not buy that —
  an aggregation over a projected field is a displayed value too.
- **A batch resolver must answer every subject it is handed; only a coordinate may be
  absent.** `resolveAcross()` varies the *context*, so a missing key means "no price in this
  currency" — a real coordinate with no row, which is what makes a filter exclude an unpriced
  variant rather than match it at zero. `resolveMany()` varies the *subject* at one fixed
  context, so a missing key names nothing and is indistinguishable from a dropped variant.
  Both consumers refuse a short result by name rather than reading a property on null.

`Criteria::filterByResolved()` is the vocabulary, deliberately separate from `filterBy()`: a
resolved value is only meaningful at a *coordinate* (a price is per currency), and a stored
fact has nowhere to put one.

**Which engine filters is deliberately not assumed.** `ProductSource::matching()` returns
identifiers and mentions no Doctrine type precisely so an implementation can be OpenSearch,
Redis or a hosted search service ([docs/data-sources.md](../data-sources.md)). A design that
reaches the resolved value through a DQL join satisfies today's implementation and quietly
undoes that seam; the materialised shape has to suit any of them. Facet counts point the same
way: they run on PostgreSQL by default and on OpenSearch where a deployment configures it
([docs/data-sources.md](../data-sources.md)), so both have to count the same materialised values.

Fields that are genuinely stored facts — `code`, `createdAt` — are filterable directly. The
rule is about fields a resolver owns.

**Price filters carry a range, not a bucket.** The tempting simplification — offer "under
500 Kč / 500–1000 / over 1000" and dodge the range vocabulary entirely — is refused on
evidence, not taste. Baymard's position is that *"users should be able to define their own
price ranges"*, and the audited storefront already does: it posts free-form
`priceMin`/`priceMax` and contains no bucket markup at all, while rendering every *other*
filter on the same page as counted checkboxes. It renders discrete options as checkboxes
when it wants them, and deliberately does not for price.

Two consequences for whoever builds this. The bounds are **derived per result set**, not fixed
globally — the audited storefront exposes a different min/max per category (face creams,
fragrances and cleansers each span their own range, several-fold apart), so a global ladder
would be wrong almost everywhere. And a slider alone cannot express a boundary: Baymard's
testing found handles *"overly sensitive"* with subjects needing repeated attempts, so a
continuous control must always be accompanied by min/max text inputs. That is a storefront
concern, but it decides the API's shape — the endpoint has to accept an arbitrary pair, so
`Criteria` needs a genuine range vocabulary.
