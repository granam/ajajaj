# Modules and roadmap

The synthesis the other documents feed into: **what the core is made of, and in what order it
gets built**. Sources are `shoptet-audit.md` (storefront), `shop-addons.md` (customer-
reported usage), `shoptet-platform-features.md` (platform capability) and `core-survey.md` (other
cores). Nothing new is asserted here — where those documents say a thing is unverified, it stays
unverified here.

**Status of this document.** The module decomposition and ordering are a proposal, not a decision.
The tier assignments come from the audit series and inherit its gaps: the **Shoptet admin has
still not been audited**, so the have-to tier is a lower bound. It will grow. Nothing below should
be read as "the scope is settled".

## The modules

Twelve, grouped by how independently they can be built. The grouping matters more than the count:
it is what tells us what can proceed in parallel and what is blocking everything else.

### Foundation — everything else sits on these

| # | Module | Owns |
|---|---|---|
| 1 | **Catalogue** | Products, variants, the three-axis taxonomy, parameters, media, brands |
| 2 | **Search** | Indexing or projection, facets with live counts, sorting, full-text (PostgreSQL by default, OpenSearch optional; ranked full-text possibly OpenSearch-only) |
| 3 | **Pricing** | Scoped prices, currencies, tax, customer-group price lists |
| 4 | **Identity** | Customers, addresses, customer groups, authentication, B2B approval |

### Transaction — the purchase path

| # | Module | Owns |
|---|---|---|
| 5 | **Cart** | Line items, quantity, applied promotions, abandonment |
| 6 | **Checkout** | Steps, shipping and payment method selection, validation |
| 7 | **Order** | The order aggregate, status workflow, history, documents |
| 8 | **Payment** | Gateway abstraction, an adapter for the shop's gateway, refunds |
| 9 | **Shipping** | Carriers, rates, free-shipping thresholds, tracking |

### Cross-cutting — consumed by all of the above

| # | Module | Owns |
|---|---|---|
| 10 | **Promotion** | Discount rules, validity windows, coupons, quantity discounts |
| 11 | **Notification** | Transactional e-mail, templates, multi-language, status triggers |
| 12 | **Integration** | Event stream, outbound webhooks, product/order feeds |

### Why these boundaries

Three of them are less obvious than the rest and are worth defending, because they came out of the
audit rather than from a generic e-commerce diagram:

**Search is a module, not a feature of Catalogue.** The audit found every facet carries a live
product count reflecting the current filter set — aggregation-shaped work that SQL `LIKE` cannot
do. Search owns an index with its own lifecycle, its own consistency story, and its own failure
mode (stale index). Folding it into Catalogue would hide all three.

**Pricing is separate from Catalogue.** Velkoobchod is confirmed active, so a product does not
have *a* price: it has a price per currency × customer group × validity window. The countdown-timer
add-on confirms validity windows are visible to customers, so the end time is part of the contract,
not an internal detail. Attaching that to the product entity would put the most volatile part of
the model inside the most stable one.

**Integration is a module, not glue.** Four of eight add-ons are e-mail or e-mail-adjacent, and
the e-mail marketing and recommendation services both consume events and feeds. The core's job
is to *emit*, not to send. Making that a named module with an owner is what stops it becoming an
afterthought bolted on per-consumer.

Note that Integration owns **notification events** only — the past-tense, fire-and-forget kind that
outsiders consume. The synchronous request-pipeline hooks that plugins use to alter behaviour are a
separate mechanism, part of the API foundation rather than of this module, and they exist from the
first endpoint. See [pipeline-hooks.md](pipeline-hooks.md).

## Dependencies

```
Catalogue ──┬─→ Search
            ├─→ Pricing ──→ Cart ──→ Checkout ──→ Order ──┬─→ Payment
            │              ↑                    │         └─→ Shipping
Identity ───┴──────────────┘                    │
                                                 ↓
Promotion ─────→ (Pricing, Cart, Order)     Notification
Integration ───→ (events from all modules)
```

**Catalogue and Identity are the two roots.** Everything downstream waits on one of them, which is
why they come first below regardless of which features are most urgent.

## Tiers

Carried from the audit series. **Have-to = the shop cannot leave Shoptet without it.**

### Have-to (confirmed)

| Feature | Module | Established by |
|---|---|---|
| Multi-axis faceted browsing with live counts | Search | `shoptet-audit.md` — observed live |
| Taxonomy that is both category and facet | Catalogue | `shoptet-audit.md` — the central structural finding |
| Six extensible marketing flags | Catalogue | `shoptet-audit.md` — filterable, so catalogue data |
| Multi-currency (three currencies) | Pricing | `shoptet-audit.md` — switcher live |
| B2B customer groups with group price list | Pricing, Identity | `shop-addons.md` — Velkoobchod confirmed active |
| Transactional e-mail, template-driven, status-triggered | Notification | `shop-addons.md` — not optional for any shop |
| Payment gateway integration | Payment | `shop-addons.md` — a card gateway live |
| Promotion validity windows exposed via API | Promotion | `shop-addons.md` — countdown add-on |
| Review integration preserving existing data + rich-result stars | Integration | `shop-addons.md` — a review service, SEO asset |
| Free-shipping threshold | Shipping | `shoptet-audit.md` — messaged on the storefront |
| Add-to-cart from listing tile | Catalogue, Cart | `shoptet-audit.md` — shapes the API response contract |

### Have-to (expected, not yet confirmed)

These are almost certainly blockers, but the admin audit has not run, so they are listed
separately rather than promoted on assumption:

Invoicing and accounting handover · Heureka / Zboží.cz / Google Shopping feeds · order exports ·
package tracking · full inventory of system e-mails · carrier configuration · variants with
per-variant price and stock (asserted in the README, **not observed** — no product detail page was
audited) · gift sets (composition behaviour unverified; the platform add-on notably cannot offer
variant choice at order time).

### Should-have

Marketing/lifecycle e-mail via the APIs of services built for it (integrate, do not build) ·
abandoned-cart events · product recommendations · a Czech social login (replicate or consciously
drop) · admin UI beyond the API · per-group product visibility (assumed by the README, **not**
documented platform-side — needs checking before it is treated as a requirement).

### Nice-to-have

PL/DE market content and carriers (the *model* is have-to, the *content* is not) · loyalty
programme · advanced merchandising rules · A/B testing.

## Build order

> **Superseded as the working order by [priorities.md](priorities.md).** The phases below order
> modules by *dependency*, which is what you want if the goal is the shortest path to replacing
> Shoptet. The decision taken 2026-08-04 was the other one — smallest working shop first — and that
> splits Catalogue apart: Product is P0, while taxonomy and search drop to P3. (Since 2026-12-06
> taxonomy is P2 and faceted search P3; P4, the performance tier, holds OpenSearch as a facet engine
> and HTTP caching and compression; text search has no tier yet.) The module boundaries and the
> dependency graph above still hold; only the sequence changed.

Six phases. Each ends at something demonstrable, because "the catalogue module is done" is not a
statement anyone can check.

**Phase 0 — foundations before features.** Doctrine and migrations; the plugin mechanism spike;
the event bus; test infrastructure; API conventions (pagination, filtering, errors, auth).

*Why first:* the plugin mechanism is the least reversible decision in the project and the runtime-
activation requirement is unresolved (see `core-survey.md`). Building three modules and then
discovering the extension model cannot support them is the expensive failure mode here.

**Phase 1 — Catalogue + Search.** The three-axis taxonomy where a concept can be both category and
facet; parameters; variants; media; live facet counts (PostgreSQL, with OpenSearch indexing optional).
*Demonstrable:* faceted browsing over real data imported from the shop, matching its live
storefront.

**Phase 2 — Pricing + Identity.** Scoped prices (currency × customer group × validity); customers,
addresses, groups; B2B registration and approval.
*Demonstrable:* a wholesale login sees wholesale prices; an anonymous visitor sees retail.

**Phase 3 — Cart + Checkout + Order.** The purchase path, order status workflow, documents.
*Demonstrable:* an order placed end to end via the API.

**Phase 4 — Payment + Shipping + Promotion.** Gateway, carriers, rates, discount rules and coupons.
*Demonstrable:* a paid order with real shipping cost and a discount applied.

**Phase 5 — Notification + Integration.** Transactional templates, multi-language, the event
stream, webhooks, feeds.
*Demonstrable:* an order confirmation arrives, and the e-mail marketing service receives the
events it needs.

*Notification lands late by dependency, not by priority — it needs Order to have something to
notify about. But its **event contract** must be designed in Phase 0, because retrofitting events
into modules that never emitted them is precisely the mistake this ordering exists to avoid.*

## What blocks the plan

1. **The Shoptet admin audit.** The single largest source of unknown scope. Until it runs, the
   have-to tier is a lower bound. Needs admin access or an API token — see `shoptet-audit.md` for
   both routes and the two data traps already documented.
2. **The plugin mechanism.** Unresolved and Phase 0. `core-survey.md` establishes that "internal
   plugins only" makes the trust problem go away but **not** the runtime-activation requirement.
3. **Product detail pages were never audited.** Variants and gift sets are asserted but unverified,
   and both are Phase 1 work.
4. **Payment gateway decision.** Whether the shop keeps its payment gateway affects checkout design
   and is a customer decision, best raised early.

## Immediate next actions

| # | Action | Why now |
|---|---|---|
| 1 | Get Shoptet admin access or an API token | Unblocks the whole scope question |
| 2 | Audit product detail pages | Cheap, no credentials needed, settles variants and gift sets |
| 3 | Spike the plugin mechanism | Least reversible decision; blocks Phase 0 |
| 4 | Install Doctrine, first migration, test infrastructure | Nothing can be built without it |
| 5 | Design the event contract | Must exist before modules that emit events are written |
| 6 | Ask the shop owner which add-ons are vital, and about the payment gateway | Their answer moves items between tiers |
