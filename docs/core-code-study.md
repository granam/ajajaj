# Reading other cores' source

`core-survey.md` compared cores from **documentation**. This is the follow-up that reads their
**code**, because documentation describes intent while code shows what intent survived contact with
reality — and the interesting parts (where an abstraction leaks, what a comment apologises for) only
exist in the source.

## Setup

Seven cores are cloned into `reference/`, which is **gitignored**:

| Core | Stack | Why it is here |
|---|---|---|
| Sylius | PHP / Symfony | Our structural reference; closest to what we are building |
| Shopware 6 | PHP / Symfony | Closest peer; the only surveyed core with a runtime extension model |
| WooCommerce | PHP / WordPress | The clearest split between mutating and notifying hooks (`apply_filters`/`do_action`) |
| Saleor | Python / GraphQL | API-first held strictly, the rule we also committed to |
| Medusa | TypeScript | Modular commerce modules |
| Vendure | TypeScript | Plugin-first, explicit about its compile-time boundary |
| Spree | Ruby on Rails | Long-lived extensible core; separates three kinds of "attribute" |

```bash
# re-create if needed — shallow, current code only, no history
git clone --depth 1 https://github.com/Sylius/Sylius.git reference/sylius
# … see the clone script in this document's commit
```

**`reference/` is read-only reference, never a dependency.** Nothing in `src/` may import from it,
and no code is copied wholesale. Licences differ across these projects and several are incompatible
with unexamined reuse — the point is to learn what problems exist and which solutions survived, not
to lift implementations.

## Four axes

Chosen because each is a decision we are about to make and cannot cheaply reverse:

1. **Product data model** — the product/variant split, and the attribute/taxonomy/option/facet
   distinction. Our audit found one concept (active ingredient) must be both a browsable category
   and a filter facet; that is the question to answer.
2. **Events and hooks** — whether other cores separate mutable interception from fire-and-forget
   notification, whether anyone lets plugins modify a query before execution, and whether anyone
   has solved relative listener ordering.
3. **Pagination and list APIs** — offset vs cursor, the cost of total counts, and how filters are
   expressed so a plugin can add one without touching core.
4. **Search integration** — index structure, indexing lifecycle, and the multi-select facet
   counting problem our shop demonstrably requires.

## Method, and its limits

Each axis is read across all seven cores by a dedicated pass, with **file:line citations required
for every claim** and "not checked" preferred over a plausible guess. That convention is inherited
from the sibling audit documents and matters more here, not less: it is very easy to read a class
name and infer a design that the implementation does not actually have.

Two limits worth stating up front:

- **Code was read, not run.** No core was installed, exercised or profiled. Claims about behaviour
  under load, or about what happens when a backend fails, are read from code paths rather than
  observed.
- **A shallow clone is a snapshot.** These are the default branches as of the clone date, which for
  several cores is a development branch rather than a stable release.

## Findings

Per-axis findings follow as they are produced. Each ends with a verdict in our terms — *steal this /
avoid this and why* — rather than a neutral summary, since the purpose is to make our decisions, not
to document theirs.

---

# Axis 1 — the product data model

## Product vs variant: the variant is the sellable unit

| Core | Always a variant? | Price lives on | Stock lives on |
|---|---|---|---|
| Sylius | Row always exists; `isSimple()` = 1 variant + 0 options | variant × channel | variant |
| Saleor | Yes; `has_variants` only gates UI | variant × channel | separate warehouse app |
| **Shopware** | **No variant entity at all** — variants are child rows of `product` | the product row (required) | the product row (required) |
| Vendure | Yes; product holds no price and no stock | variant × channel/currency | variant × location |
| Medusa | Yes; no money fields in the product module at all | separate pricing module | separate inventory module |
| Spree | Yes, enforced by a `default_variant` validation | variant | variant |
| WooCommerce | No — simple products are a post with meta | post meta, denormalised into a lookup table | same lookup table |

**Steal:** the Vendure/Medusa rule — *the variant is the sellable unit; the product is a container
with no money and no stock*. It deletes a whole class of "which price wins" bugs. Create an implicit
default variant on product creation (Spree's validation is the honest version) so the API can never
return a priceless product.

This resolves the open question in `priorities.md`: **variants are P0, not P1.** Not because
the shop demonstrably needs them — that is still unverified — but because retrofitting the
product/variant split later means moving price and stock between tables, which is the expensive kind
of migration. The cheap version is a variant that exists and is usually invisible.

**Avoid:** Shopware's parent/child self-reference with per-field inheritance flags. Every read needs
`COALESCE(child.x, parent.x)` resolved by a bespoke data-abstraction layer rather than by SQL — which
is precisely why Shopware cannot use plain Doctrine. Also avoid WooCommerce's "denormalise into a
lookup table because the real model is unqueryable".

## The critical split: taxonomy vs attribute vs option vs facet

Our requirement, from `shoptet-audit.md`: **"collagen" must be simultaneously a browsable category
(own URL, breadcrumb, SEO copy) and a facet checkbox on other category pages** — without maintaining
it twice. Four designs exist across the seven cores. **Only two can express this.**

**Vendure — a Collection *is* a saved facet query.** `FacetValue` attaches to products and variants;
`Collection` is a tree carrying slug, description and SEO copy, plus a JSON `filters` column holding
a configurable operation — canonically `facetValueFilter`. So "collagen" is one `FacetValue`, and the
browsable page is a `Collection` filtered on it. One source of truth; the URL and breadcrumb live on
the Collection, the checkbox on the FacetValue. Notably Vendure has **no separate attribute entity**
at all — descriptive-only data goes to custom fields.

**Shopware — one value table, two join tables.** `PropertyGroupOption` is a single table of values,
linked to a product either as a *property* (descriptive/filterable) or as an *option* (variant-
driving) through different join tables. Filterability is a boolean on the **group**, not a separate
entity. Categories bridge to it via `product_stream`: a dynamic category whose stream filters on
property IDs. Same value drives both, zero duplication.

**Saleor — one `Attribute` entity, behaviour as flags:** `is_variant_only`,
`visible_in_storefront`, `filterable_in_storefront`, `available_in_grid`. Category is a separate tree
and a product has exactly **one** category FK. An attribute value can *point at* a category, but that
is a pointer, not identity — two rows to maintain.

**The conflaters, and why they fail our requirement:**

- **Sylius** has `ProductAttribute` (descriptive EAV), `ProductOption` (variant-driving) and `Taxon`
  (nested-set tree) as **three unrelated hierarchies with no bridge**, and ships *no* filterable-
  attribute concept in core — faceting is a plugin concern. This is the worst case for us: collagen
  would exist as a Taxon *and* as an attribute value, kept in sync by hand. Worth stating plainly,
  since Sylius is our structural reference and the one we know best.
- **WooCommerce** is the only core making attribute ≡ taxonomy literally: every global attribute
  becomes a WordPress taxonomy, and one `attribute_public` flag gives it a browsable archive URL.
  Elegant in principle; the cost is a denormalised lookup table with its own regenerator, and a
  32-byte taxonomy-name limit leaking into the domain.
- **Spree** makes options double as facets via a `filterable` flag — and in 6.0 *removed* rule-based
  categories, deliberately splitting "browsable tree" from "rule-driven set". Worth noting: they
  moved away from the thing we are moving toward, which is a datapoint to understand rather than
  ignore.

### One canonical list, not a parallel branch

Baymard's over-categorization research ([what-people-say.md](what-people-say.md)) sharpens this
requirement beyond "a term can play both roles". **75% of sites get this wrong**, and 54% wrongly
implement attributes as categories — with the measured consequence that users cannot compare across
silos, must reapply filters in each, and conclude products do not exist.

So the constraint is stronger than the data model alone implies: **`/kolagen` and
`/pletove-kremy?ingredient=kolagen` must resolve to the same canonical result set**, over the same
index, with the same facets available. The category page is an *entry path that pre-applies a facet*,
never a separate catalogue branch with its own listing logic.

That is a design rule for the Resolve stage, not just for the schema — and it is much cheaper to hold
from the first endpoint than to reconcile once two listing paths exist.

### Verdict

Take **Vendure's shape with Shopware's flag vocabulary**:

1. **One term table** holding "collagen", grouped, with the group carrying `filterable`,
   `visible_on_detail` and `drives_variants` booleans. Do **not** model property/option/facet as
   separate entities — the distinction is behavioural, and every core that made it structural cannot
   express our requirement.
   **A term's display label must be separate from its canonical value from day one.** 62% of sites
   fail to explain industry-specific filter jargon, and our catalogue is full of INCI names —
   "Niacinamide", "Tocopherol". Retrofitting a label onto a value already used as a key, in a
   translation table, across an index, is exactly the painful kind of change.
2. **A separate category tree** owning URL, slug, breadcrumb and SEO copy, with an optional
   **`jsonb` filter column** so a category can be *defined as* `term = collagen`. URL and SEO on the
   category, checkbox on the term, one source of truth for membership.
3. **Materialise category↔product** into an explicit table — needed for OpenSearch indexing anyway.

## Extensibility: two tiers, not one

Approaches found: Vendure registers **real typed columns** from config at boot; Saleor uses `jsonb`
metadata with **GIN indexes**; Shopware uses a JSON column (inside the *translation* table); Sylius
uses **EAV with typed columns** (`text_value`, `integer_value`, …); WooCommerce uses unbounded post
meta, which is why it needs lookup tables.

**Verdict — two tiers.** A `jsonb metadata` column with a GIN index for genuinely arbitrary plugin
data (Saleor's version is proven, and PostgreSQL makes it queryable in a way MySQL JSON does not),
plus a registry emitting **real columns** for anything that will be filtered or sorted on.

**Avoid Sylius-style EAV for filterable data.** Filtering on N attributes means N self-joins. We are
on OpenSearch: facets belong in the index, and Postgres stays normalised. (Since 2026-12-06
OpenSearch is optional and PostgreSQL counts facets by default, from real columns or the
projection, so the verdict against EAV stands; see [data-sources.md](data-sources.md).)

## Translations: separate table, and translate the slug

Near-universal across the cores: a separate `*_translation` table keyed `(entity_id, locale)`.
Shopware's product row has **no name column at all**. Saleor and Vendure additionally **translate the
slug**.

**Verdict:** separate translation table; translate slug and SEO copy, not just the name — `/kolagen`
now, `/kollagen` for DE later. **Translate attribute-value labels too**, or the CZ facet labels are
stuck. Do not use a JSON column: we want `WHERE locale = 'cs' AND slug = ?` to use an index.

**One place we deliberately diverge.** Shopware resolves the fallback at index time and
`fillFallbackTranslation` overwrites in place, so the document holds the *resolved* string with no
trace it was filled — which is exactly why its storefront cannot report untranslated content. We keep
a parallel `*_locale` field per translatable field, so the fallback stays visible in API responses.
See [product-model.md](product-model.md). The information is free at index time and unrecoverable
afterwards without a reindex.

**Not checked** (stated rather than guessed): Saleor/Spree stock tables, Medusa pricing and
translation storage, Shopware's inheritance resolver, and any core's facet query/indexing code —
that is Axis 4's job.

---

# Axis 2 — events and hooks

The pass most directly aimed at our own design ([pipeline-hooks.md](pipeline-hooks.md),
[listener-ordering.md](listener-ordering.md)). It confirmed the shape and found three gaps.

## Confirmed

**The two-mechanism split is real, and WooCommerce shows why it survives.** `apply_filters` returns
a value; `do_action` returns nothing. Woo's own code has 2242 of the former and 827 of the latter,
and a grep for `return do_action` finds **zero** violations. The split holds not because it is
documented but because **PHP makes the wrong thing unrepresentable** — `do_action` has no return
value to abuse. That is the lesson to copy: enforce structurally, not by convention.

**Our four stages already exist in Shopware, in the same order.** Its product-listing route runs
`prepare()` → dispatch a criteria event → `load()` → `process()` + a result event. Resolve, Build,
Fetch, Render, arrived at independently.

**Typed criteria for the Build stage is the right call.** Shopware hands plugins a `Criteria` object
with `addFilter()`, `addSorting()`, `addAssociation('categories.media.thumbnails')` — intent over a
field graph, compiled to SQL by the framework. The contrast is instructive: **Sylius hands plugins a
real `QueryBuilder`**, so extensions need DQL knowledge; **WooCommerce bottoms out in SQL string
concatenation**, with its own code carrying a `phpcs:ignore ...InterpolatedNotPrepared` suppression.
Our rule that no Doctrine leaks outside Build is what keeps us in the first camp.

## Our ordering design exists in Vendure — and its implementation has a bug

Vendure implements `before`/`after` relative ordering with ids, which confirms the idea is
reachable. But its resolver is a **recursive insert, not a topological sort**, and:

- **Cycle detection only checks the direct reciprocal pair.** A three-node cycle — A after B, B
  after C, C after A — is *not detected* and recurses until the stack overflows.
- **Unknown targets are silently ignored.** A typo in `after:` degrades to arbitrary order with no
  error.
- Ordering is recomputed on every registration, making it O(n²) and dependent on registration order.

**Our compile-time topological sort is strictly better than the only existing implementation** — as
long as we add what Vendure lacks: full cycle detection, and **failing the build on an unknown
target** rather than ignoring it. Both were already specified in `listener-ordering.md`; this
confirms they are the load-bearing parts, not polish.

Meanwhile the best argument *for* relative ordering came from Shopware's numeric one — a listing
processor tagged `priority: 1000` with the comment *"priority needs to be higher than of all other
processors to make custom filters passed in compressed criteria to work"*. A magic number encoding a
real dependency, in a comment, where nothing can check it.

Saleor is the low-water mark: **no ordering mechanism at all**, plugins run in settings-file order —
in a chain where every plugin can mutate the value.

## Three gaps in our design

**1. No error stage.** Shopware's newest abstraction unifies interception and notification into
`.pre` / `.post` / **`.error`** phases, where an error listener may supply a fallback result and
swallow the exception. Our four stages have no failure hook. When Fetch throws, a plugin cannot
substitute a cached or degraded result. Either add a stage or decide explicitly that pipeline
failures are unrecoverable — but it should be a decision, not an omission.

**2. No short-circuit.** Shopware lets a `.pre` listener set a result and stop propagation, skipping
the core operation entirely. Legitimate uses are obvious: a cache hit, or sourcing a product from an
external PIM. Our Build stage as specified cannot skip Fetch.

**3. Compile-time ordering conflicts with per-tenant listeners.** Shopware's plugins are
per-sales-channel; Saleor's are per-channel and configured in the database. If our listener set is
fixed at container-compile time, a listener cannot be enabled for one tenant without a rebuild.

> **Resolved** in [determinism-and-activation.md](determinism-and-activation.md): compile the whole
> graph including inactive listeners and freeze the order; gate execution at runtime with an
> activation register. Ordering and activation turn out to be independent axes, so this was never
> the conflict it appeared to be.

## What we had not considered at all

**Transaction boundaries.** Do blocking listeners run inside the database transaction? Inside means
a slow listener holds locks; outside means it cannot see uncommitted data. Neither is free and the
answer may differ per stage. Notification events in particular must fire **after commit** — or we
webhook an order that then gets rolled back. Vendure documents a related failure: a subscriber
holding an `EntityManager` across a completing transaction throws `QueryRunnerAlreadyReleased`.

**Latency budget.** Vendure logs a warning when any blocking handler exceeds 100 ms. With mutation
allowed inline at four stages, one slow listener degrades every request. Per-listener timing and a
slow-listener warning are cheap now and hard to retrofit.

**`kernel.reset` is a service contract, not an afterthought.** Shopware tags ~50 services with
`kernel.reset`, **including decorators**, because it assumes long-running workers. Our worker-mode
constraint means stateful pipeline listeners need the same treatment. The counter-example is
WooCommerce's `WC_Query::$chosen_attributes` — a `static` lazily memoised from `$_GET`, which under a
worker would leak across requests exactly as the survey warned.

**Enforcement must be structural.** "Notification listeners must not mutate" as a *rule* will be
violated on day one. Two cores enforce it properly: Woo through a return-less API, and **Spree by
serialising the payload** and reconstructing it in the subscriber — so mutation is structurally
impossible. Our notification listeners should receive an immutable or serialised DTO, never the live
entity.

**Shopware's webhook dispatcher is the pattern for the notification bus:** it *decorates* the real
dispatcher, calls the inner dispatch first, then hands a whitelisted subset to webhooks. External
consumers physically cannot mutate, because they run after the inner dispatch returns — and only
explicitly hookable events are exposed at all.

**Not checked:** Medusa's event-bus dispatch internals, and whether Sylius uses numeric priority for
its API query extensions.

---

# Axis 3 — pagination and list APIs

## Offset is the default everywhere; only Saleor does keyset

Six of seven cores paginate by offset. **Saleor is the only one with true cursor/keyset
pagination** — the cursor is a base64 of the *sort field values*, not an offset, with arity
validated against the active sort so a changed sort invalidates the cursor. It overfetches by one
row to answer `hasNextPage`.

The most interesting datapoint is negative: **Vendure is GraphQL and deliberately does not use Relay
connections.** It exposes `skip`/`take` with hard caps — 100 for the shop API, 1000 for admin — and
throws when exceeded. A mature GraphQL core looked at cursors and declined.

**Nobody rewrites deep OFFSET into keyset.** The only defence anywhere is a hard cap. Result drift —
items shifting between pages while a customer browses — is unaddressed in every core except Saleor,
where keyset makes it structurally impossible.

### Verdict

**Keyset first, offset available and capped.** Cursor = base64 of the sort tuple plus a tiebreaker
PK. In PostgreSQL use native row-value comparison — `(a, b, id) > (?, ?, ?)` — which uses a matching
composite index directly, rather than the expanded OR tree Django forces on Saleor.

**Validate the ordering, not its arity** — this line said "arity-validated" after Saleor, and the
implementation followed it. Arity is only equivalent to the ordering while every pair of orderings
the API accepts differs in length, which holds by accident of there being two sortable fields, one
of them the tiebreaker. Record the field *and* direction of each clause in the cursor and compare
those, so a third sort field does not silently reopen it.

**Always append a unique tiebreaker to every sort.** Without it, keyset silently skips or repeats
rows — a bug that only appears under concurrent writes and is close to unreproducible.

Offset stays for admin grids, hard-capped with a 400 pointing at the cursor beyond the ceiling.

## Total counts: Shopware's tri-state is the idea worth taking

`COUNT(*)` over a large filtered set is expensive, and most cores pay it on every request: Vendure's
`totalItems` is non-nullable in the schema, so it *cannot* be skipped.

**Shopware makes it tri-state and defaults to none:** `none` / `exact` / `next-pages`. The middle
mode is the clever one — it fetches six pages' worth of rows plus one and counts what came back. No
`COUNT(*)` at all, and enough to render "next 5 pages".

Saleor gets the same property for free from GraphQL: `totalCount` is passed as a *callable* and the
query only runs if the client actually selects the field.

### Verdict

`?countMode=none|estimate|exact`, **defaulting to `none`**. Never return a total the client did not ask
for. For `estimate`, prefer PostgreSQL `EXPLAIN (FORMAT JSON)` row estimates or a `LIMIT n+1` probe
("1000+ results") over Shopware's row-fetch hack.

> **Demand-side check (UX research, 2026-08).** The reasoning above is entirely about cost. Two
> passes then asked the other question — whether shoppers *want* an exact total — the second aimed
> specifically at disproving the first's null result. It did not.
>
> **Nobody has measured this.** There is no published experiment manipulating count exactness
> (exact / approximate / capped / absent) and measuring conversion, filter engagement, zero-result
> rate or task success — for either the overall total or per-facet counts. That is a *verified* null
> rather than an unsearched gap: Baymard's material was probed three ways, the whole Flamenco corpus
> was checked, and the search covered CRO databases, search vendors and the academic venues. Nothing
> here says exact counts have no value; it says the question has never been put to a test.
>
> **The revealed preference of the two biggest search vendors is to stop counting exactly.**
> Elasticsearch since 7.0 counts accurately only to 10,000 and then reports a lower bound —
> *"you may be able to show them 'more than 10,000 hits'"* — still the default in 8.x/9.x. Algolia
> approximates past a **50 ms latency budget** and publishes an `exhaustive` object with *separate*
> booleans for `nbHits` and `facetsCount`. Both justify it purely on compute cost and cite no user
> study, and Elastic's user sentence is conditional throughout, so this is evidence about *perceived*
> value and about the absence of measurement — not proof that exactness does not matter.
>
> **What this changes here: nothing about the tri-state, one thing about `estimate`.** Defaulting to
> `none` is vindicated, and keeping `exact` costs nothing because it is opt-in. But if `estimate`
> ever ships it must **publish its own exhaustiveness**, the way Algolia does — a client cannot be
> left to guess whether `total` is a fact or a floor. That is a contract decision, and cheaper to
> make now than to retrofit.
>
> Two supporting observations, neither of them measured user behaviour:
>
> - **The audited storefront publishes exact totals at every catalogue size** — a three-digit
>   "… položek celkem" on one category, and a small non-round number on a sibling, so it is a
>   real total rather than a page tally. For a Shoptet-shaped shop, exact is the convention a
>   merchant will expect.
> - **Cursor paging makes the total *more* useful, not less.** Users were observed reading the
>   pagination link count as a proxy for result-set size; removing numbered pages removes that
>   signal, which argues for publishing the number explicitly rather than for dropping it.
>
> **Per-facet counts are a different question with a better answer.** Their documented role is
> mechanical rather than informational: because every navigable link carries a preview of how many
> results it leads to, links yielding zero can be suppressed — Plaisant's companion report is titled
> *"The end of zero-hit queries"*. Note what that is and is not: an *architectural* property (the
> zero is visible before the round trip), not a measured drop in observed zero-hit rate, which no
> paper reports. The closest controlled test is Plaisant et al. 1999 — n=12, counterbalanced,
> presence versus absence of a count preview — finding faster task times, significantly higher
> satisfaction, and a bounded downside of only ~10% slowdown when the counts were irrelevant to the
> task.
>
> ⚠️ **Do not cite Yee et al. CHI 2003 as evidence about counts**, however often it is cited that
> way. It is a sound 32-participant study, and its baseline did deliberately withhold counts — but
> counts varied alongside the facet sidebar, hierarchical metadata, layout, sorting and page size,
> so no count-specific inference is licensed. Its only count-specific data is qualitative: 9 of 32
> participants praised query previews unprompted.
>
> **Still untested by anyone: whether facet counts must be exact.** Algolia's `facetsCount` flag is
> the shipped precedent for approximating them. That makes it a free engineering choice rather than
> a user-facing one — the cheapest saving available in this whole area.

## Filter conventions: the Shopware Criteria object

The architectural property that matters: Shopware's filters address **entity field paths validated
against the entity definition**, so a plugin that adds a field gets filtering, sorting *and*
aggregation with **zero core changes**. Sorting is an ordered list, so multi-field sort is native.

Compare Sylius/API Platform, where each filter is a hand-written service class registered per
resource — a plugin adding a filter edits core metadata. And avoid Spree's Ransack suffixes
(`?q[price_gteq]=`), which couple the public API to ORM predicates and need regex allowlisting to be
safe.

### Verdict

A typed, nestable Criteria object: `filter` as an array of typed nodes, `sort` as an **ordered
array** (never a JSON object — key order is not a contract), plus `includes`. Accept it as a
URL projection on `GET` for cacheability and as a body on `POST /search` for complex cases.

**Reject unknown filter fields loudly.** Silently ignoring an unrecognised filter is how a query
meant to restrict a B2B catalogue returns everything.

---

# Axis 4 — search and faceting

## Coverage, stated up front

**Only Shopware ships a real search-engine integration** — and it already talks OpenSearch natively.
Vendure's Elasticsearch plugin is *not in this clone*; only its SQL-backed default search is.
Sylius, Saleor, Medusa and WooCommerce have no ES/OpenSearch integration in core at all. Spree
documents a pluggable provider and ships a Meilisearch one.

So the findings below rest on **Shopware and Spree**, not on seven cores. Worth stating plainly: the
thing our shop most demonstrably needs is the thing almost no core solves in its core.

## The multi-select facet problem: Shopware solves it, behind a flag

The requirement from `shoptet-audit.md`: selecting brand A must **not** shrink the brand counts, but
**must** shrink the skin-type counts.

Shopware implements exactly this. User selections go into **post-filters** rather than filters; then
each facet's aggregation is wrapped in a filter aggregation carrying *all selections except that
facet's own*. Textbook filtered-aggregation-per-facet.

**But it is off by default.** Without an opt-in parameter, aggregations are computed *unfiltered* —
every facet shows global counts ignoring the applied filters entirely. Only the storefront sets the
flag.

**Vendure's SQL path gets it wrong**: it counts facets over the fully filtered query, so selecting
brand A collapses the brand facet to only A. Spree's database path *does* implement disjunctive
faceting, with a separate scope per option type — honest about the cost, since it needs one grouped
count per option-value set.

### Verdict

Take Shopware's post-filter model and **make it the only mode**. A default that produces
plausible-but-wrong counts is worse than one that is obviously broken, because nobody files a bug
against a number that merely looks off.

**Do not use `nested` documents for facet values.** Shopware needs ~85 lines of nested/reverse-nested
tree surgery purely because its facet values live in nested docs — and a `_count: 1` field injected
into every nested object just to make cardinality countable. With PostgreSQL as source of truth,
index facets as **flat keyword arrays per attribute** (`facet.active_ingredient: [...]`) and let
OpenSearch return **IDs and counts only**, with Postgres supplying labels, media and sort order.
Shopware already does that last part, and it is the pattern to keep.

**"Ingredient is category *and* facet" is a non-problem at index time** — put the same ID in both
`category_ids` and `facet.active_ingredient`. On the ingredient's own category page, seed the base
query from the category and omit that facet from the sidebar so it cannot self-filter.

## Prices in the index: avoid the field matrix

> **Sharpened by the pricing analysis** ([pricing.md](pricing.md)): the problem is not only that
> Shopware's matrix is slow — it is that **a rules-engine pricing model cannot be fully represented
> in an index at all**. Medusa indexes raw amounts rather than resolved ones; Spree indexes only the
> lowest price. Only Shopware materialises the resolved matrix, and it needs a `max_rule_prices`
> guard to stop it exploding. The consequence for us: **choose a small indexable dimension set
> (currency × customer group) and accept that anything outside it cannot be sorted or
> range-filtered.**

Shopware flattens the price matrix into **dynamic fields per (price-rule × currency × tax-state)**,
then resolves one per request with a **painless script**. The cardinality explodes, and every price
filter, sort and range aggregation runs a script — unprofilable and slow.

Vendure instead multiplies rows: one index row per (variant × language × channel).

**Verdict:** with our dimensions (currency × customer group) small and known, prefer pre-resolved
flat fields and plain `range` queries over scripts.

## Indexing lifecycle, and a bug not to copy

Shopware's shape is right: versioned index plus alias, replicas and refresh disabled during build,
atomic alias swap at the end.

**The bug:** progress is a database countdown decremented *before* the bulk call succeeds, and bulk
errors only throw in the test environment — in production they are logged and swallowed. So **a
partially failed index can still flip the alias.** The shop then serves an incomplete catalogue with
nothing but a log line to say so.

**Verdict:** track per-batch success, refuse the swap on any error, and verify the document count
against Postgres before swapping.

## The dual data path — where we should diverge

Shopware's search is authoritative for the ID list and counts; **MySQL is authoritative for the
entities**, because `_source` is disabled and only IDs come back. That is a genuinely good property:
a stale index affects ordering and counts but can never display a stale price.

> **Correction (source-verified, 2026-08).** Both halves of that sentence are wrong about Shopware,
> though the design goal is still worth wanting. `_source` is not disabled — the indexed document is
> attached to the entity as the `search` extension by `ProductListingLoader::addExtensions()`. And
> the property fails even with ids-only hydration: the price-filter slider bounds come from a
> `StatsAggregation` over `product.cheapestPrice`, hydrated as raw index numbers and rendered
> directly, so a stale index *does* display a stale price. Counts and aggregations are not the same
> risk class — **an aggregation over a resolved field is itself a displayed value.** See the
> correction in [data-sources.md](data-sources.md) for the rule we keep instead.

Its fallback, though, is a trap: **any throwable is caught, logged, and silently delegated to SQL.**
The SQL path must then support every facet — and the price script has no SQL equivalent, so the
fallback quietly returns *different* results.

**Verdict, and both this axis and Axis 3 reached it independently:** copy the decorator and the
shared-criteria contract, but make the fallback policy **explicit per endpoint**. For faceted
browsing, **fail loudly** — 503 with `Retry-After` — rather than fall back. An unindexed SQL fallback
computing live facet counts is precisely the query that will take the database down, and it would do
so at the moment search is already broken. Silent fallback is acceptable only for low-cardinality
admin lookups. (Since 2026-12-06 this binds a deployment that chose OpenSearch; PostgreSQL is the
default facet engine, see [data-sources.md](data-sources.md).)

Expose index staleness (an `indexed_at` watermark) rather than hiding it. Shopware communicates
staleness to clients not at all.

## What we would have underestimated

- **Aggregation count is the real cost driver.** Six facet groups means roughly seven sub-searches
  per request. `terms` aggregations are also *approximate* above the shard size — fine for 23
  ingredients, silently truncating for a growing brand list.
- **Partial updates arrive as a stampede.** Shopware updates the index synchronously inside the web
  request, with an alias-existence round trip per call. A price import touching 50k products would
  hammer OpenSearch from inside a request. Debounce into the queue.
- **"In stock" is a decision, not an attribute.** Whether it means `stock > 0` or something
  closeout-aware must be settled *before* the first index build, because changing it means a full
  reindex.
