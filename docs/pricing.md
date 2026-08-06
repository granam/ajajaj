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

## Deliberately not P0

Currency conversion, price lists, quantity tiers, per-country rates, promotion stacking. All wait for
evidence rather than anticipation — but the *interface* is designed knowing they are coming.

One thing the analysis should settle before we commit: whether other cores store an explicit price
per currency or convert from a base at runtime. A converted price (×25.4 → 1187.45 Kč) is not a price
any Czech shop would display, which suggests explicit per-currency prices — but that is a hypothesis
to check, not a conclusion.
