# Pricing

Pricing is module #3 in [modules-and-roadmap.md](modules-and-roadmap.md), and it is separated from
Catalogue for a reason worth restating: **a product does not have *a* price.** It has one per
currency, per customer group, per validity window — and later per country. That is the most volatile
part of the model, and putting it inside the most stable part (the product) is how cores end up with
a price column they cannot remove.

The audit established that three of those dimensions are **already live** on the shop we must
replace, not speculative:

| Dimension | Evidence |
|---|---|
| **Currency** | Three currencies shown side by side on the storefront |
| **Customer group** | Velkoobchod add-on confirmed active — B2B has its own price list |
| **Validity window** | A countdown-timer add-on is installed, so the *end time* is customer-visible |
| Country | Not yet — but Poland and Germany are stated markets |

## What P0 builds

**A seam plus the smallest honest implementation**, the same shape as `ImageStorage` in
[product-model.md](product-model.md): define the interface now so the eventual model is a new class
rather than a refactor, and implement only what today's shop needs.

P0 is **single-currency, VAT-inclusive** — which is what a Czech consumer storefront actually is.
The `Money` embeddable on `ProductVariant` is that implementation, and it is explicitly a
placeholder.

What the seam must survive without changing:

- adding prices in further currencies per variant,
- adding a customer-group dimension when B2B lands,
- adding validity windows when promotions land,
- adding VAT-exclusive presentation for B2B, and per-country rates for PL/DE.

If any of those forces the *interface* to change rather than just adding an implementation, the seam
was drawn in the wrong place.

## The fork that has to be decided early

**Gross or net storage.** Czech consumers are quoted VAT-inclusive; B2B customers expect
VAT-exclusive. These are not two presentations of one number — rounding differs, and a price rounded
to a pleasing gross figure (399 Kč) has an ugly net counterpart, while a clean net figure produces an
ugly gross one. Whichever is stored is the one that stays exact.

For a Czech consumer shop, **gross is the number the merchant actually chooses**, so storing gross
and deriving net is the honest direction. That needs confirming against how the shop prices its
B2B tier before it is settled.

## What the source analysis found

Read across the seven cloned cores plus commercetools' documentation.

### Nobody converts currency at runtime — the hypothesis holds

**Not one core treats a base price plus an exchange rate as the source of truth.** Every capable core
stores an **explicit price row per currency**. The failure mode is visible in WooCommerce's plugin
ecosystem, which is the only place the pattern appears: hooking `woocommerce_product_get_price` to
multiply by a rate leaves the denormalised `wc_product_meta_lookup.min_price` stale, so **price-range
filtering and runtime conversion are structurally incompatible**.

That settles the P0 decision to refuse rather than convert — the resolver throwing
`PriceNotAvailable` for an unpriced currency is the same choice every core made.

### Two mistakes to avoid, in order

1. **Runtime conversion as source of truth.** Above. Nobody does it; the one ecosystem that tries it
   breaks its own filtering.
2. **Precomputing a price into a column, mutated on a schedule.** Three of seven cores do this and
   all three suffer for it. WooCommerce runs a **cron that rewrites `_price`** when a sale starts — so
   *if cron does not fire, the sale does not start*. Sylius and Saleor overwrite prices
   destructively, which is precisely why both had to retrofit a price-history table to answer "what
   was this before".

   Our P0 resolver computes at read time and stores nothing, which avoids this by construction. Worth
   keeping that property deliberately rather than by accident.

### Price history is a legal requirement, and it belongs in P0

**EU Omnibus** requires showing the lowest price of the previous 30 days when advertising a discount.
Spree implements it natively (`Spree::PriceHistory`, with `prior_price` returning the 30-day minimum);
Sylius has the equivalent (`ChannelPricingLogEntry`) — and notably **both are retrofits around
destructive price writes**.

We sell in the Czech Republic, so this is not optional. It is an **append-only table**, cheap to add
now and awkward to backfill later — the same argument that put the variant entity in P0. It should be
in the schema before the first per-currency price row exists.

### The rule-combination semantic must be decided before the unique constraint

This is the finding most likely to bite, because it looks like an implementation detail and is
actually a schema decision.

**Medusa's rule engine is AND-only** — a price applies when *every* rule matches
(`rules_count = 0 OR matched_count = rules_count`). Expressing "customer group A **or** group B"
requires duplicating price rows. **Spree supports both**, via a `match_policy` of `all|any`, and
resolves overlaps by **merchant-controlled explicit ordering, first match wins** — where Medusa
computes specificity and falls back to the cheapest.

For a shop owner reasoning about which B2B list applies to a given customer, explicit ordering is far
more predictable than a computed tiebreak. And whether one price row can serve several groups changes
the unique constraint on the price table, so it cannot be deferred past the first migration.

### Correction to an earlier note in this project

Spree was previously described here as currency-only. **That is wrong.** Spree 5 ships a full
rules-based engine — `Spree::PriceList` with typed rule subclasses including `CustomerGroupRule`,
plus channel, market, zone and volume rules, and a unique index on
`(variant_id, currency, price_list_id)`. It also carries `starts_at`/`ends_at` on the price list,
evaluated at query time in the store's timezone. It belongs alongside Shopware and Medusa as a
capable model, and is arguably the closest fit to what we need.

### A rules engine cannot be fully represented in a search index

The most consequential finding, because it constrains the *pricing* model from the *search* side —
and `core-code-study.md` already committed us to OpenSearch-primary listings with facet counts.

Three cores prove it independently:

- **Medusa** has an index module, and it indexes **raw** `amount` / `currency_code` /
  `price_list_id` — *not* the rule-resolved `calculated_amount`. Rules, quantity bands and
  preferences are simply absent from the document.
- **Spree's** Meilisearch provider collapses the same way: one document per market × locale carrying
  only the **lowest** price.
- **Shopware** is the only core that materialises the resolved matrix — and pays for it with
  `2 × 2 × |rules| × |currencies|` dynamic fields, guarded by a `dal.max_rule_prices` limit.

So the rule is: **decide the indexable dimension set deliberately, and keep it small.** Currency ×
customer group as flattened OpenSearch fields is fine. Arbitrary rule attributes are not — anything
outside that set must be resolved *after* retrieval, which means **it cannot be sorted or
range-filtered on**.

That is a real product constraint, not just an implementation one: "sort by price" and "filter
100–500 Kč" only work over dimensions we chose to flatten. Better to know that before promising a
pricing model whose results cannot be browsed.

It also gives the earlier decision a second justification. `core-code-study.md` rejected Shopware's
price field-matrix on performance grounds (a painless script per filter, sort and range aggregation);
this says the same design also caps how many rules can exist at all.

### Validity windows must be evaluated in the query, never precomputed

Of seven cores, **three mutate a stored price on a schedule** (Sylius, Saleor, WooCommerce) and two
evaluate the window at query time (Medusa via `starts_at <= now() <= ends_at` in the SELECT, Spree
via a `current` scope in the store's timezone).

WooCommerce's version is the cautionary one: a **cron job rewrites `_price`** when a sale starts, so
*if cron does not fire, the sale never starts*.

Our shop has a **customer-visible countdown** (the audit found the add-on installed), which means the
end time is part of the contract. Only query-time evaluation can honour that safely — a precomputed
price and a displayed countdown can disagree, and the customer sees the disagreement.

### One extensibility trap

Medusa's dimensions are genuinely open — `PriceRule.attribute` is untyped text matched against a
flattened context, and a workflow hook injects new dimensions with **zero migrations**. But its
**tax-inclusivity switch is hard-coded** to `region_id | currency_code`, with a "for now" comment in
the source. Generic schema, closed in code.

The lesson for us is narrow and useful: **whichever dimension controls gross-versus-net presentation
must be as extensible as the others**, because B2B tax display is exactly the case that will need a
dimension the original author did not anticipate.

## Deliberately not P0

Currency conversion, price lists, quantity tiers, per-country rates, promotion stacking. All wait for
evidence rather than anticipation — but the *interface* is designed knowing they are coming.

One thing the analysis should settle before we commit: whether other cores store an explicit price
per currency or convert from a base at runtime. A converted price (×25.4 → 1187.45 Kč) is not a price
any Czech shop would display, which suggests explicit per-currency prices — but that is a hypothesis
to check, not a conclusion.
