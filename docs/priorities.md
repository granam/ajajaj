# Priorities

Companion to `modules-and-roadmap.md`. That document decomposes the core into modules and orders
them by dependency. This one answers a different question: **what is absolutely necessary, what is
almost necessary, and what waits** — ordered so that the smallest useful thing exists first.

## The decision this rests on

Two goals were in tension and only one can set the order:

- **Smallest working shop** — build the least that is usable, learn from it, widen from there.
- **Parity with a rich platform first** — the have-to tier *is* the MVP, because a core missing
  what a shop of this kind relies on cannot run one.

**Decided (2026-08-04): smallest working shop.** Parity is deliberately far off. *(Reworded
2026-12-14: the rejected option was first stated as the shortest path to moving the audited shop
off Shoptet. The project no longer has that goal, and the choice reads the same for any shop of
this kind.)* The consequence is that the have-to tier from the audit — faceted search especially —
is *not* the MVP, and that is intentional rather than an oversight.

**Also decided: no order model in step 1.** Orders are handled outside the system (phone, e-mail,
paper) until the catalogue is real. See "What this costs us" below — this one has a bill attached,
and it is worth paying with eyes open.

## The foundation stone is Product, not Catalogue

`modules-and-roadmap.md` treats Catalogue as one module: products, variants, taxonomy, parameters,
media, brands. For sequencing that is too coarse — almost none of it is needed to sell one article.

Split by what selling a single article actually requires:

| Piece | Needed for one article? | Why |
|---|---|---|
| Product — name, code, price, availability, description | **Yes** | This is the atom. Without it there is no shop |
| Media (images) | **Nearly** | You can sell without a photo; you cannot sell cosmetics without one |
| Variants | No | Only once an article has sizes or shades |
| Taxonomy (product type / skin type / ingredient) | No | Needed to *browse*, not to *sell* |
| Filtering parameters | No | Same |
| Brand | No | It is a taxonomy axis |
| Search + facets | No | Irrelevant at 5 products; essential at 500 |

**Taxonomy and search are a scaling response, not a foundation.** With twenty products a flat list
works. The audit made faceting look urgent because the shop has hundreds of SKUs across three
axes — that is a *parity* requirement, and parity is not what this order optimises for.
(Since 2026-12-06 categories are P2: still no foundation, but placed with the real shop rather than
with parity. Facets stay P3. See "Reordered 2026-12-06: categories earlier, performance in
its own tier" below.)

## Priority tiers

### P0 — absolutely necessary

Without these there is nothing, or what exists cannot be built on.

| # | Thing | Note |
|---|---|---|
| 1 | ✅ **Persistence** — Doctrine, migrations, test infrastructure | Nothing can be built without it |
| 2 | ✅ **API conventions** — pagination, filtering, error shape, auth | Every endpoint inherits these; retrofitting them breaks published contracts. Shape settled by [core-code-study.md](core-code-study.md) — keyset-first with a tiebreaker, `?countMode=none\|estimate\|exact` defaulting to `none`, typed Criteria object, unknown filters rejected loudly. Plus the operational conventions below. **Auth is the one part still outstanding** |
| 3 | ✅ **Product + variant entities** — price and stock on the *variant* | The atom. See below on why the variant is here and not in P1 |
| 4 | ✅ **Product read API** — list and detail | The minimum that makes the shop *knowable* |
| 5 | **Product write API / import** | A product nobody can create is not a product. **Bulk mutation is part of this, not a later addition** — see below |

Items 1–4 are built. What landed with the read API, beyond the endpoints themselves:

- **The pipeline** (`src/Pipeline/`) — Resolve → Build → Fetch → Render, with relative hook ordering
  resolved by topological sort and a cycle refused by name at first use. Activation is a runtime
  seam (`HookActivation`) with an all-active implementation until plugins exist.
- **The data-source seam** (`src/Catalogue/Source/`) — `ProductSource` takes criteria and returns
  identifiers, no Doctrine type in the contract. Swapping it to OpenSearch is one line of
  `services.yaml`, per [data-sources.md](data-sources.md); choosing OpenSearch for facets as well
  changes the failure mode, and the published parameters once an OpenSearch-only feature exists
  (same document).
- **Keyset pagination with a tiebreaker**, proven by a test that inserts a product mid-pagination and
  asserts the following page neither repeats nor skips.

The detail endpoint deliberately does *not* run the pipeline — a single product by code has no
criteria to resolve and no page to build. There is a test asserting that, so routing it through
later is a deliberate change rather than an accident.

**Auth is the gap in item 2.** Every endpoint so far is public, which is correct for a catalogue and
will not be for writes. It has to be settled before item 5, not after.

At the end of P0 a customer can learn what the shop sells and phone to order it. By the standard
chosen above, that is a shop.

### Bulk mutation is a core seam, not admin polish

The strongest merchant evidence in [what-people-say.md](what-people-say.md). Merchants measure a
platform in **clicks × daily repetitions** — *"I'm doing this 24-25 times PER DAY"* — and the best
"fast admin" quote found in ~1700 Czech reviews is from someone who **left Shoptet** precisely over
bulk editing: *"bez exportů importů v excelu při hromadných úpravách"*. WooCommerce's own 2026 epic
concedes "inefficient bulk operations" push merchants to external tools.

Three mechanisms this forces into the write path from the start, all cheap now and expensive later:

- **Bulk mutations travel a different code path than single-item ones**, and integrations that model
  only the order-driven path corrupt data silently. Whatever emits events on a single update must
  emit them for a bulk update too, or the notification stream lies.
- **Partial-update semantics must be explicit, and in three states, not two.** `absent` ≠ `empty` ≠
  `explicit clear`, all three distinguishable in the payload. Every open-source core surveyed loses
  data here — WooCommerce correctly preserves an *omitted* column, then **silently disables stock
  management when the cell is present but blank**, so the safest-looking import (export, edit one
  column, re-import) is the one that breaks the shop.

  **Shoptet documents the same rule**, which shows it is what merchants already expect: an omitted
  column preserves the value, a present-but-empty column clears it. Getting this right is table
  stakes rather than a differentiator — the win is elsewhere, below.
- **The match key is part of the contract, not an implementation detail.** Medusa matches updates by
  product ID only, so a handle-keyed file silently creates duplicates; Spree matches by slug and
  documents that editing the slug creates a duplicate record; **Shoptet matches by product code and
  silently creates a new product when a row does not match** — a typo becomes a duplicate.

  This is where an import can genuinely do better than all of them, and it is cheap: explicit
  **`update-only` / `upsert` / `create-only`** modes, plus a **dry-run diff** reporting *"N update,
  M create, K unmatched"* before anything commits. It removes the main reason merchants fear imports
  — and on Shoptet, importing is the *only* way to change price, stock or categories in bulk.

**The differentiator, stated plainly.** Shoptet's in-admin bulk edit covers **delete, visibility and
flags — nothing else**. Price, stock and categories require the export/Excel/import round-trip. Those
are the daily-churn fields for a several-hundred-SKU shop, which is why a merchant left over exactly
this. A core wins here by **making the product list itself the editing surface**: multi-select with
inline edit of price, stock, category, visibility and flags, and **relative operators** (`+10%`,
`×1.2`, `set to`) rather than absolute values only. The competitor he moved to already does this.

One structural note that connects to P0 item 2: **on Shoptet, filtering the list you want to bulk-edit
is a paid add-on** (parametric filters need Business tier or above). Selection gates the operation, so
admin-side faceted filtering has to be free and core — the same facet engine serving the storefront
and the admin.
- **Bulk mutation is an API capability, not an admin feature.** Saleor has no import mutation at all
  and has deprecated product export; Medusa documents that its dashboard pages cannot be customised
  beyond widget injection. Both effectively tell an operator with real bulk needs to build their own
  admin. If our bulk operations live only in a UI, we reproduce that.

**And one addition to P0 item 3, because it is a schema decision:** stock should be an **append-only
ledger**, not a mutable quantity. The documented corruption — a warehouse adjustment orphaning a
delta because integrations model only order-driven changes — stops being possible when both paths are
the same path. It also makes stock history answerable, which the Shoptet audit shows Shoptet
cannot do for purchase prices.

### Operational API conventions

Shoptet's API is gated and closed, but its *operational* contract is the best-specified example
found in the whole study ([what-people-say.md](what-people-say.md)), and conventions like these are
cheap to adopt now and painful to add once clients exist:

- **A live rate-budget header on every response**, with cost-proportional accounting — so a client
  can see how much budget a call consumed rather than discovering a limit by hitting it.
- **`423 Locked` as an idempotency guard** for operations already in flight. **Done** — `Idempotency-Key` is honoured on `POST /products`, and the in-flight case is the one it exists for: a repeat of a request that has not finished answers `423`, because nothing is stored yet and letting both through is how two identical requests become two products. See [write-api.md](write-api.md#idempotency-designed-in-and-now-implemented).
- **Webhooks metadata-only by default**, with an explicitly documented **at-least-once, no-ordering**
  contract. Promising ordering is how integrations quietly corrupt data.
- **A dated breaking-change changelog**, which is the visible half of the deprecation policy that
  `what-people-say.md` argues must exist before it is needed.

### P1 — almost necessary

The shop works without these, but visibly poorly.

| # | Thing | Why it is not P0 |
|---|---|---|
| 6 | **Media** — images, gallery | Cosmetics do not sell without photos; but the shop is *functional* without them |
| 7 | **Stock** — quantity, availability states | P0 has a boolean; real selling needs a number |
| 8 | **Variants** — *the entity*, not the UI | **Moved to P0** — see below |
| 9 | **Flat listing + simple filter** | At ~50 products a list stops being usable before facets are due |
| 10 | **Admin authentication** | Someone must be allowed to write products, and not everyone |

### P2 — needed to be a real shop

Where "a catalogue with a phone number" becomes commerce, and a catalogue a customer browses by
category.

| # | Thing |
|---|---|
| 11 | **Order model** — recorded orders, even if created by an admin |
| 12 | **Identity** — customers, addresses |
| 13 | **Cart + Checkout** — self-service purchase |
| 14 | **Payment** — gateway integration |
| 15 | **Shipping** — carriers, rates, free-shipping threshold |
| 16 | **Transactional e-mail** — order confirmation is not optional once orders exist |
| 17 | **Categories** — the three-axis taxonomy, browsable; its terms become facets in item 18. Moved from P3 on 2026-12-06; source `shoptet-audit.md` |

### P3 — needed for a complete shop

The audit's have-to tier that the MVP ordering deliberately defers. **None of this is optional for
a complete shop** — it is postponed, not dropped.

| # | Thing | Source |
|---|---|---|
| 18 | Faceted search with live counts, on PostgreSQL ([Issue #134](https://github.com/granam/ajajaj/issues/134)) | `shoptet-audit.md` — primary navigation on the live shop |
| 19 | Multi-currency pricing (three currencies) | `shoptet-audit.md` |
| 20 | B2B customer groups with group price lists | `shop-addons.md` — Velkoobchod confirmed |
| 21 | Promotions with validity windows exposed via API | `shop-addons.md` |
| 22 | Six extensible marketing flags | `shoptet-audit.md` |
| 23 | Review integration preserving the collected reviews | `shop-addons.md` — SEO asset |
| 24 | Event stream, webhooks, feeds (e-mail marketing, recommendations) | `shop-addons.md` |
| 25 | Invoicing, accounting handover, comparison-shopping feeds | **Admin audit not done — this list will grow** |

### P4 — performance, no new features

What makes the shop faster or able to carry more, while a client gets the same features and the same
results for the same criteria. What may differ is how fresh an answer is and how it fails: a cached
answer may be as stale as its `Cache-Control` allows, `stale-while-revalidate` included
([http-caching.md](http-caching.md)), and a deployment that chose OpenSearch answers 503 while
OpenSearch is down ([data-sources.md](data-sources.md)). **Nothing here may add a feature**: a
feature that needs OpenSearch, or anything else listed here, sits in its own tier and takes the
infrastructure it needs with it, never a P4 item. None is planned yet; see "supported only with
OpenSearch" in [data-sources.md](data-sources.md).

| # | Thing | Why it waits |
|---|---|---|
| 26 | OpenSearch as a second facet engine ([Issue #136](https://github.com/granam/ajajaj/issues/136)) | PostgreSQL is to serve the same facets with the same counts (item 18); only a bigger catalogue or heavier traffic needs a second engine |
| 27 | Compress catalogue responses that the vendor media type leaves uncompressed ([Issue #100](https://github.com/granam/ajajaj/issues/100)) | Correct answers today, about nine times the bytes they need |
| 28 | Cache headers the catalogue deserves ([Issue #103](https://github.com/granam/ajajaj/issues/103)) | Shape settled in [http-caching.md](http-caching.md); correct for any cache in the path on its own, and item 29 needs it first |
| 29 | A bounded shared cache: Caddy built with Souin ([Issue #104](https://github.com/granam/ajajaj/issues/104)) | Needs item 28 first; its memory bound on a 4 GB host is still to be stated |
| 30 | Cacheability from declared hook determinism, not a runtime latch ([Issue #105](https://github.com/granam/ajajaj/issues/105)) | No hook would flip it yet; once item 28 marks answers `public`, it must land before a non-deterministic hook does |
| 31 | Surrogate keys from the read path, purged when a projection changes ([Issue #106](https://github.com/granam/ajajaj/issues/106)) | Invalidation for the cache in item 29 |
| 32 | `ETag` and `304`, once a cache and a tag set exist ([Issue #107](https://github.com/granam/ajajaj/issues/107)) | Needs items 29 and 31 first, or real traffic showing transfer dominating even after compression, which would restore the simpler body-hash `ETag` instead ([etag-and-conditional-requests.md](etag-and-conditional-requests.md)) |

### P5 — later

PL/DE market content and carriers (the *model* is a design constraint now; the *content* is not) ·
loyalty · advanced merchandising · A/B testing · admin UI beyond the API.

## What this costs us

Deferring the order model is the significant call here, and it has a bill:

**Order is the anchor eight other modules attach to.** Payment attaches to order. Shipping attaches
to order. Notification notifies about orders. The Integration event stream is mostly order events —
An e-mail marketing service's purchase-behaviour and abandoned-cart feeds are order data.
Deferring Order defers one module but *blocks* the design validation of several.

**Consequence, accepted deliberately:** *notification* events cannot be validated against a real
emitter in P0/P1, because there are no lifecycle events to emit yet. Two ways to handle that, and
the choice is not made:

- **Design the notification contract now anyway**, from the audit's known consumers (the e-mail
  marketing and recommendation services), and accept it is unvalidated until P2.
- **Defer it entirely** and accept the retrofit cost when Order arrives.

The first is cheaper if the design is close to right; the second is cheaper if it is not. Worth
revisiting when P1 is done and the shape of the domain is clearer — not now, on no evidence.

**This does not apply to pipeline hooks**, which are a different mechanism and *are* P0 — see
[pipeline-hooks.md](pipeline-hooks.md). A bare product list already runs the full request pipeline,
so those extension points exist and are designable from the first endpoint.

**Also deferred with it:** any notion of stock *reservation*. P1 stock is a number that a human
decrements. That is correct for phone orders and wrong the moment checkout exists.

## Reordered by the source study

**Variants moved P1 → P0** on the evidence in [core-code-study.md](core-code-study.md). Five of the
seven cores read put price and stock on the **variant**, not the product; Vendure and Medusa hold no
money on the product at all.

The reason is not that the shop demonstrably needs variants — that is *still* unverified. It is
that the product/variant split decides **which table price and stock live in**. Adding a variant
entity later means moving those columns, which is the expensive kind of migration, and every read
path and API response written before then assumed the old shape.

So P0 includes the variant *entity*, with an implicit default variant created alongside every
product. What stays out of P0 is everything variants imply for the *interface* — selectors, option
combinations, per-variant media. A P0 product has exactly one variant nobody ever sees.

**Settled 2026-08-05:** four product detail pages and the gift-set category were audited.
**The shop uses no variants at all** — gift sets are ordinary products with their own codes, and
multi-packs are separate products rather than variants. So variant *selection* is P3, while the
variant *entity* stays P0 for the reason above. See [product-model.md](product-model.md).

**Confirmed by evidence, not reordered:** putting faceted browsing ahead of text search is right.
Baymard's own apparel study found **only 10% of participants used search, and only after browsing
failed** — the widely-quoted "30–50% use search" figure is vendor-sourced
([what-people-say.md](what-people-say.md)). Two things do move up within search when it arrives:
**symptom queries** ("dry skin", "redness" — our own facet vocabulary, 37% of sites fail them) and
**non-product queries** (shipping, returns — 66% fail, the worst measured and the cheapest to fix).

## Reordered 2026-12-06: categories earlier, performance in its own tier

- **Categories moved P3 → P2** (item 17), by the project owner's decision. They are still no
  foundation (see "The foundation stone is Product, not Catalogue"), but they come with the real
  shop rather than with parity. Facets stay in P3 (item 18) and build on the same terms.
- **A new P4 holds performance work that adds no feature**, and the old "later" tier became P5.
  OpenSearch as a facet engine went there first, because the same day PostgreSQL was chosen to
  serve facets with exact counts ([data-sources.md](data-sources.md)), so a second engine only
  makes a bigger shop faster. The HTTP caching and compression cards followed (items 27–32).
- **Text search has no tier yet.** If ranked text search ends up "supported only with OpenSearch",
  the OpenSearch service comes with it to that tier, by the P4 rule; item 26, the facet engine,
  stays in P4.

## A challenge to "internal plugins only"

`core-survey.md` concluded that first-party-only plugins with full access is safe, because the
mechanisms other cores built to constrain plugins exist to defend against untrusted code.

[what-people-say.md](what-people-say.md) shows that argument is only half the story. **WooCommerce,
Solidus and Saleor are each independently retreating from open extensibility** — and not for security
reasons. WooCommerce states it will "favor explicit APIs and interfaces for integrations over action
and filter hooks"; Solidus's stated goal is "no more `class_eval`"; Saleor deprecated its entire
plugin API in favour of apps. What bit them was **evolvability**: with unrestricted extension points,
the core cannot change without breaking extensions, so it stops changing.

Trusted authorship removes the security argument. It does not remove that one. The practical
consequence is not to abandon internal-plugins-only, but to **build the narrow typed seams first**
([data-sources.md](data-sources.md), [pipeline-hooks.md](pipeline-hooks.md)) rather than starting
permissive and constraining later — because the retrofit is what none of those three cores could do
cheaply.

The admin research sharpens this into a rule that resolves the apparent contradiction. Saleor and
Shopware independently built **two tiers**: a sandboxed declarative one and a privileged in-process
one. Neither sandbox can add a column to a list or a field to a form — so anyone needing that drops
to the privileged tier, which is exactly where their documented breakage lives.

**The failure was not sandboxing. It was that the sandbox could not express what operators needed**,
which forced a second unsafe tier to exist alongside it. So: **one tier, sanctioned but genuinely
capable.** A seam that can add a column removes the reason to reach around it — and "can a plugin get
a new field into a list response" becomes a design test we can apply now, long before an admin exists.

## Pricing constraints that land in P0

From [pricing.md](pricing.md), where the reasoning and evidence are. Both are schema decisions, which
is why they cannot wait for the pricing module proper:

- **Price history is an EU legal requirement, not a feature.** Omnibus requires showing the lowest
  price of the previous 30 days when advertising a discount. It is an append-only table, cheap now
  and awkward to backfill. Two of the cores that have it retrofitted it *around destructive price
  writes* — a mistake we avoid by computing prices at read time and never mutating a price column.
- **Whether one price row can serve several customer groups decides the unique constraint.** Medusa's
  rule engine is AND-only, so "group A or group B" means duplicating rows; Spree supports `any`
  semantics with merchant-controlled ordering. That choice shapes the price table's unique index, so
  it must be made before the first pricing migration rather than discovered by it.

## Decisions the source study forced early

Two things turn out to be cheaper to decide now than to change later, both from
[core-code-study.md](core-code-study.md):

**What "in stock" means.** Whether it is `stock > 0` or something closeout-aware has to be settled
before the first OpenSearch index is built, because changing it means a full reindex. It looks like
a P1 detail and is actually a P0 commitment. (Since 2026-12-06 OpenSearch is optional, so the
reindex cost falls on a deployment that chooses it; the meaning is pinned in P0 regardless, by the
published `Availability` cases in [stock.md](implementation/stock.md).)

**A deployment that chose OpenSearch never falls back to PostgreSQL for facet counts, and failure is
loud.** Both the search and the pagination passes reached that conclusion independently: an
unindexed SQL fallback computing live facet counts is exactly the query that takes the database
down, and it would do so at the moment search is already broken. Faceted browsing fails with 503 and
`Retry-After` instead. (Since 2026-12-06 PostgreSQL is to be the default facet engine and
OpenSearch an optional one; see [data-sources.md](data-sources.md).)

## Open questions that could reorder this
2. **The admin audit has not run.** P3 item 25 is a placeholder for unknown scope. It will grow.
3. **The plugin mechanism is unresolved.** Not in the tiers above because it is orthogonal — but it
   is the least reversible decision in the project, and every P0 item is written either with it or
   without it.

## Immediate next actions

| # | Action | Blocks |
|---|---|---|
| 1 | Audit the shop's product detail pages | Whether variants are P0 — changes the entity shape |
| 2 | Install Doctrine + migrations + test infrastructure | Everything (P0 #1) |
| 3 | Decide API conventions | Every endpoint (P0 #2) |
| 4 | Spike the plugin mechanism | How every P0 item is written |
| 5 | Get Shoptet admin access or an API token | P3 scope, and the import path for real data |
