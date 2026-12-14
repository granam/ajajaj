# Stock and availability

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing availability, stock or the availability filter.**

## Stock: availability now, quantity later

`Ajajaj\Stock` answers one question — **can this be sold** — through `AvailabilityResolver`,
and deliberately cannot answer "how many". P0 is `FlagAvailabilityResolver`, reading a
merchant-set `available` boolean on the variant. That is what the audited shop has too: its
storefront exposes a single "Na skladě" checkbox and no level at all
([docs/shoptet-audit.md](../shoptet-audit.md)).

**Quantity is absent from the interface on purpose.** Adding `quantity(): int` later is
additive; adding it now would force this implementation to invent a number it does not have,
and every storefront would render that number immediately. When the append-only ledger lands
it is a *different implementation* of the same interface, plus a separate counting interface —
so a caller that only needs sellability never depends on one that can count.

`Availability` is an enum of four cases, of which P0 returns two. `on_backorder` and
`pre_order` exist in the contract from the start, are published in the OpenAPI schema, and are
never returned by the flag implementation — a boolean cannot distinguish "none now, more on
Tuesday" from "none, and none promised", and guessing would publish a fact we do not have. A
client written today therefore already handles the states the ledger will produce, which is
what stops adding one being a breaking change. Same reasoning as `PriceContext` carrying a
customer group it does not yet use.

The published field is a **string enum, never a boolean and never a count**. Reflection sees
only `string`, so the cases are listed in an `#[ApiProperty(openapiContext:)]` — asserted
against `Availability::cases()` rather than a second hand-written list, so a case added and
forgotten fails a test instead of shipping as a state the documentation denies exists.

### Filtering by it: `?availability=`, and what the name settles

`GET /products?availability=in_stock,on_backorder` keeps products with a variant in one of
the named states. Three decisions are baked into that spelling, each refusing a cheaper one:

**The parameter names the state, not a boolean.** `?available=true` reads better today and
cannot survive the ledger: `on_backorder` is sellable without being in stock, so a boolean
would have to pick one of them and would then mean something different once stock is counted.
The four cases are already published on the DTO precisely so a client handles them, and the
filter reuses that same vocabulary rather than inventing a second one beside it.

**Several states are a union, and no state is a default.** Comma-separated values are what
ticking two boxes of one facet means; an equality filter would make that two requests a client
merges itself. And an unfiltered `GET /products` still returns everything — a default hiding
unsellable rows is a trap for every export and integration that never thinks to ask for what
it is not being shown, and it makes "how many products are there" quietly unanswerable. A
storefront wanting sellable-only asks.

**It filters the projection, never `product_variant.is_available`.** The provider builds a
`ResolvedFilter::anyOf(ProjectedField::Availability, …)`, so the listing agrees with the
product page by construction rather than by both happening to read the same column while
`FlagAvailabilityResolver` is a passthrough. Nothing new materialises it: the projector
already writes an `availability` row per variant at the empty coordinate, and the invalidation
listener already re-projects when the flag changes ([docs/projection.md](../projection.md)).
That is why this filter needed no migration and no new resolver — the whole cost was paid by
the projection, which is what that mechanism exists for.

An unknown state is refused with `query-parameter-invalid` rather than ignored, and one bad
state refuses the whole filter: accepting the rest would answer a narrower question than the
client asked, with no way for it to notice. A state nothing is in yet — `pre_order` today — is
a valid ask and an empty page, not a 400.
