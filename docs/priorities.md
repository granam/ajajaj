# Priorities

Companion to `modules-and-roadmap.md`. That document decomposes the core into modules and orders
them by dependency. This one answers a different question: **what is absolutely necessary, what is
almost necessary, and what waits** — ordered so that the smallest useful thing exists first.

## The decision this rests on

Two goals were in tension and only one can set the order:

- **Smallest working shop** — build the least that is usable, learn from it, widen from there.
- **Shortest path to replacing Shoptet** — the have-to tier *is* the MVP, because a core that
  cannot do what the shop does today cannot replace Shoptet.

**Decided (2026-08-04): smallest working shop.** Cutover is deliberately far off. The consequence
is that the have-to tier from the audit — faceted search especially — is *not* the MVP, and that
is intentional rather than an oversight.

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
axes — that is a *migration* requirement, and migration is not what this order optimises for.

## Priority tiers

### P0 — absolutely necessary

Without these there is nothing, or what exists cannot be built on.

| # | Thing | Note |
|---|---|---|
| 1 | **Persistence** — Doctrine, migrations, test infrastructure | Nothing can be built without it |
| 2 | **API conventions** — pagination, filtering, error shape, auth | Every endpoint inherits these; retrofitting them breaks published contracts |
| 3 | **Product entity** — name, code, price, availability, description | The atom |
| 4 | **Product read API** — list and detail | The minimum that makes the shop *knowable* |
| 5 | **Product write API / import** | A product nobody can create is not a product |

At the end of P0 a customer can learn what the shop sells and phone to order it. By the standard
chosen above, that is a shop.

### P1 — almost necessary

The shop works without these, but visibly poorly.

| # | Thing | Why it is not P0 |
|---|---|---|
| 6 | **Media** — images, gallery | Cosmetics do not sell without photos; but the shop is *functional* without them |
| 7 | **Stock** — quantity, availability states | P0 has a boolean; real selling needs a number |
| 8 | **Variants** — per-variant price and stock | **Unverified** (see below); needed as soon as one article has shades |
| 9 | **Flat listing + simple filter** | At ~50 products a list stops being usable before facets are due |
| 10 | **Admin authentication** | Someone must be allowed to write products, and not everyone |

### P2 — needed to be a real shop

Where "a catalogue with a phone number" becomes commerce.

| # | Thing |
|---|---|
| 11 | **Order model** — recorded orders, even if created by an admin |
| 12 | **Identity** — customers, addresses |
| 13 | **Cart + Checkout** — self-service purchase |
| 14 | **Payment** — gateway integration |
| 15 | **Shipping** — carriers, rates, free-shipping threshold |
| 16 | **Transactional e-mail** — order confirmation is not optional once orders exist |

### P3 — needed to replace Shoptet

The audit's have-to tier that the MVP ordering deliberately defers. **None of this is optional for
cutover** — it is postponed, not dropped.

| # | Thing | Source |
|---|---|---|
| 17 | Three-axis taxonomy where a concept is both category and facet | `shoptet-audit.md` |
| 18 | Faceted search with live counts (OpenSearch) | `shoptet-audit.md` — primary navigation on the live shop |
| 19 | Multi-currency pricing (three currencies) | `shoptet-audit.md` |
| 20 | B2B customer groups with group price lists | `shop-addons.md` — Velkoobchod confirmed |
| 21 | Promotions with validity windows exposed via API | `shop-addons.md` |
| 22 | Six extensible marketing flags | `shoptet-audit.md` |
| 23 | Review integration preserving the collected reviews | `shop-addons.md` — SEO asset |
| 24 | Event stream, webhooks, feeds (e-mail marketing, recommendations) | `shop-addons.md` |
| 25 | Invoicing, accounting handover, comparison-shopping feeds | **Admin audit not done — this list will grow** |

### P4 — later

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

## Open questions that could reorder this

1. **Variants are unverified.** The README asserts them and Shoptet supports up to 512 per product,
   but **no product detail page was ever audited** (`shoptet-audit.md`). If the shop's articles
   have shades or sizes, variants move from P1 to P0 — the product entity's shape depends on it.
   *Cheap to settle: open a few product pages. No credentials needed.*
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
