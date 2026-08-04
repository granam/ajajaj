# Shoptet platform capabilities, from the public docs

> **How to read this.** Shoptet is studied here as an example of a rich e-commerce environment,
> not as a specification to copy. "Migration" and "cutover" below mean a shop moving onto this
> core from such a platform, and a "migration blocker" is a have-to requirement: something a shop
> of this kind cannot run without.

Companion to `shoptet-audit.md`. That document records what the shop **does**; this one
records what the Shoptet platform **can do**, from `podpora.shoptet.cz` on 2026-08-04.

**The distinction is the whole point and must not be collapsed.** A feature listed here is a
candidate, not a requirement. Shoptet ships a large surface, much of it as paid add-ons that a
given shop may never have enabled. Only the admin can say which of these the shop actually
uses, and that is still the gating question.

Sources are listed at the end, tagged `[P1]`…`[P8]`, all from Shoptet's own documentation.
`[read]` means the page was fetched and read; `[search]` means the claim rests on a search-result
summary and its details are unverified. All consulted 2026-08-04.

What this *is* good for: it turns the admin walkthrough from open-ended exploration into a
checklist, and — as it turned out — it corrects things the storefront alone got wrong.

## Corrections to the storefront audit

Two conclusions in `shoptet-audit.md` were drawn from storefront evidence and are wrong or
unsafe in light of the platform docs. They are corrected here and in that document.

### B2B: the platform has real customer groups

> **Since confirmed.** The customer has reported that the paid **Velkoobchod** add-on is active on
> the shop (see `shop-addons.md`), so the capability below is not merely available —
> it is in use, and B2B group pricing is a migration blocker.

The storefront audit concluded that the shop's B2B is "marketing, not a system", and suggested
group pricing might therefore not be a migration blocker. **That inference was unsound.** Shoptet
supports, under Zákazníci → Skupiny `[P1]` [read], `[P2]` [search]:

- customer groups, each with its own **price list** (`Výchozí ceník`),
- **`Vyžaduje autorizaci`** — manual approval of registrations, documented as the mechanism for
  verifying wholesale legitimacy,
- a **`Velkoobchodní skupina`** flag marking orders as wholesale,
- per-group maximum discount, default order status and invoice payment terms,
- registration into a group gated by an `Allowed for registration` flag,
- loyalty discount tiers configurable **per group** (e.g. retail 2% from 2 000 Kč, wholesale 4%).

Multiple price lists require the paid **Velkoobchod** add-on.

So the capability exists and is exactly the shape the ajajaj README assumed. What the storefront
showed is only that *anonymous visitors* see open prices on that category — which is equally
consistent with a properly-configured wholesale group whose pricing simply is not visible until
login. **The open question is unchanged but correctly framed: does the shop have the Velkoobchod
add-on and a configured wholesale group?** That is an admin question, and it decides whether group
pricing is have-to or should-have. It should not be pre-judged either way.

Note the docs are silent on **per-group product/category visibility restrictions** — price lists
per group are documented, visibility filtering is not. The README assumes both. Worth verifying
separately.

### Reviews: both mechanisms exist

The storefront audit noted no rating stars and speculated between native reviews and Heureka.
Shoptet has **both**, and they are different things:

- **Hodnocení produktů a obchodu** — native product and shop ratings, with automated post-purchase
  e-mails requesting a review. `[P3]` [search]
- **Heureka "Ověřeno zákazníky"** — Heureka mails its own two questionnaires (shop experience,
  then product) and a Shoptet add-on displays those ratings on the shop. `[P3]` [search]

Which of the two the shop uses decides whether migration means **moving review data** or
**re-pointing a third-party widget**. Still an admin question, but now a precise one.

## Catalogue model — settles several open questions

- **Parameters split in two, exactly as we suspected** `[P4]` [read]**.** Shoptet distinguishes
  **filtrovací parametry** (filtering — drive the faceted sidebar) from **popisné parametry**
  (descriptive — shown to customers, not filterable). This is a platform-level split matching the survey's
  Saleor/Spree findings, and it means the shop's ingredient and skin-type facets are almost
  certainly *filtering parameters* rather than categories. Combined with the storefront finding
  that they are ALSO browsable categories with their own URLs, this suggests they are maintained
  **twice** in Shoptet today — as parameters and as categories. Confirming that is high-value: if
  true, "define once, both roles derived" is not just cleaner, it removes real duplicated
  maintenance the customer is doing by hand.
- **Categories** `[P4]` [read] — a product has one default category and can sit in several
  simultaneously. Consistent with the multi-axis browsing observed live.
- **Variants** — up to **512 per product** `[P5]` [search], created from variant templates, each
  with independent price and stock `[P4]` [read]. Confirms the README's per-variant price/stock
  claim at platform level.
- **Item type** (`typ položky`) `[P4]` [read] — new product / product set / secondhand / service,
  and it is sent to price comparison engines. A small enumeration we will need, driven by feed
  requirements.
- **Product fields** worth noting for migration `[P4]` [read]: name (doubles as SEO title), URL,
  short and long description, gallery, flags, brand, supplier, warranty period, visibility, HS
  code for customs, weight in kg plus dimensions, atypical-shipping flag.
- **Pricing fields** `[P4]` [read]: selling price, **price coefficient**, standard/reference price
  (for showing a discount), **purchase price**, promotional price; multiple currencies and tax
  rates.

### Product sets (gift sets) — the model is more constrained than expected

The README lists gift sets as "a sellable product composed of other products". Shoptet's
implementation, which is a paid add-on `[P6]` [read]:

- a set names its component products and a quantity of each; components must already exist;
- the set carries **its own price**, independent of components — and its **purchase price
  auto-sums** the components' purchase prices, overridable;
- **variants cannot be chosen at order time.** A set fixes one specific variant per component.
  The documented example: a "hat + gloves" set must fix gloves size M; the customer cannot pick;
- set availability mirrors component availability — all components must share availability status,
  and with multiple warehouses must be in the same warehouse;
- the docs do **not** state whether selling a set decrements component stock. Unresolved, and it
  matters — it is the difference between a set being a bundle and being its own stocked item.

The "no variant choice in a set" constraint is a real product limitation, not just an
implementation detail. If the shop's gift sets work around it, that workaround is worth seeing.
And it is an open question for our own design whether we should reproduce the constraint or lift
it — lifting it is a genuine improvement, but it changes stock and pricing semantics.

## Operations — the half the storefront cannot show

This is the checklist for the admin walkthrough.

### Invoicing and documents

Six document types `[P7]` [read]: **tax document (invoice)**, **proforma**, **credit note
(dobropis)**, **delivery note**, **payment receipt**, and the **order** itself.

- Documents can be **generated automatically on order-status change**, configured per status in
  Nastavení → Objednávky → Stavy. Credit notes auto-generate only on the system status *Cancelled*.
- **Numbering** is a configurable prefix supporting date variables (`%YYYY%`, `%MM%`, `%DD%`) plus
  an incrementing series, with configurable length and start number.
- Claims compliance with Czech VAT law (zákon 235/2004 Sb.); supports **ISDOC 6.0.2** for
  electronic invoicing and QR payment codes on documents.
- A **Pokladna** (cash register) add-on exists, with A4/80mm/58mm receipt formats and terminal
  printing via Shoptet Pay.

Document numbering continuity is a classic migration trap: invoice series must continue unbroken
across the cutover, and the new core must be able to adopt an existing prefix and counter.

### Feeds and comparison shopping

- **Heureka** `[P8]` [read]: a product feed at `/heureka/export/products.xml` plus a **separate
  availability feed** that updates immediately on stock change. The extended feed can include
  descriptive parameters, filtering parameters, alternative variant images and related products.
- Also referenced by the docs `[P8]` [read]: **Zboží.cz, Google Shopping, Glami, Seznam Nákupy** —
  named in that page's navigation only; their feed behaviour was not examined.

The availability-feed-updates-immediately behaviour is a real-time integration requirement, not a
nightly cron. Worth noting for our architecture.

### Carriers, shipping and accounting

All three from `[P9]` [search] — the add-on marketplace and export help pages, via search summary
rather than direct reads:

- **Shoptet Balíky** and **Balíkobot** add-ons: labels, carrier handover and parcel tracking from
  the admin; a tracking button appears on the order once in transit. Zásilkovna+ is separate.
- **Order export** at Objednávky → Export, though Shoptet steers users to carrier integration
  instead of manual export.
- **Accounting** add-ons connecting to **Money S3, ABRA Flexi, Kros** and others.

Which carriers, which accounting system, and whether handover is via add-on or export are all
admin questions with direct migration consequences.

### Discounts

Confirmed as distinct mechanisms `[P2]` [search]: **objemové slevy** (volume), **věrnostní slevy**
(loyalty, tiered per customer group), **discount coupons**, and quantity discounts. Each has its
own help page; the distinctness is from the page titles and the loyalty-tier description, not from
reading each in full. This matches a known API trap — quantity discounts apply as a `priceRatio`
coefficient rather than a line item, and `priceRatio` also carries percentage coupons
and loyalty discounts, so attribution requires cross-checking.

The multiplicity matters for our model: at least four distinct discount mechanisms, some stacking.
The commercetools scoped-price recommendation covers group and validity-window pricing but does
**not** by itself express volume tiers or coupons — those are a promotion engine, a separate
subsystem.

## What this does not settle

Everything here is *platform capability*. None of it says what the shop has enabled, and several
of the most important items are **paid add-ons** (Velkoobchod, Sady produktů, Skladové
hospodářství, Balíky, accounting connectors) that may or may not be active on this shop.

The tiered feature list still requires the admin, or an API token. What has changed is that the
walkthrough now has a checklist and specific questions to answer first:

1. ~~Is the **Velkoobchod** add-on active?~~ **Answered: yes** (`shop-addons.md`). The
   follow-ups remain: how many price lists, is registration approval on, is per-group *product
   visibility* used (docs cover per-group pricing but are silent on visibility).
2. Are ingredient and skin type maintained as **filtering parameters, categories, or both**?

Question 2 is answerable in minutes with access, and it changes the design. See
`shop-addons.md` for what the customer's confirmed add-on list settles and what it opens —
notably that e-mail is a subsystem, not a feature.

## Sources

All Shoptet's own documentation, consulted 2026-08-04. `[read]` = page fetched and read;
`[search]` = search-result summary only, details unverified.

| # | Source | Used for |
|---|---|---|
| `[P1]` | [Skupiny zákazníků](https://podpora.shoptet.cz/skupiny-zakazniku/) [read] | Per-group price list, `Vyžaduje autorizaci` approval, max discount, default order status/payment terms; Velkoobchod add-on requirement; **silence on per-group product visibility** |
| `[P2]` | [Velkoobchod](https://podpora.shoptet.cz/velkoobchod/), [Věrnostní slevy](https://podpora.shoptet.cz/vernostni-slevy/), [Objemové slevy](https://podpora.shoptet.cz/objemove-slevy/), [Zákazníci](https://podpora.shoptet.cz/zakaznici/) [search] | Wholesale-group flag; registration into groups; per-group loyalty tiers (retail 2% / wholesale 4% from 2 000 Kč); the four distinct discount mechanisms |
| `[P3]` | [Hodnocení produktů a obchodu](https://podpora.shoptet.cz/hodnoceni-produktu-a-obchodu/), [Heureka – Ověřeno zákazníky](https://podpora.shoptet.cz/heureka-certifikat-overeno-zakazniky-a-mereni-konverzi/) [search] | Native ratings with automated review-request e-mails; Heureka's two questionnaires and the display add-on |
| `[P4]` | [Produkty](https://podpora.shoptet.cz/hc/cs/articles/360022996712-Produkty) [read] | Product fields; filtrovací vs popisné parametry; default + multiple categories; item type; pricing fields incl. purchase price and coefficient; warehouse add-on |
| `[P5]` | [Šablony variant](https://podpora.shoptet.cz/sablony-variant/) [search] | The 512-variants-per-product limit and variant templates |
| `[P6]` | [Sady produktů](https://podpora.shoptet.cz/sady-produktu/) [read] | Set composition and own price; purchase price auto-sums components; **no variant choice at order time**; availability/warehouse constraints; paid add-on. **Component-stock decrement is not stated on this page** |
| `[P7]` | [Fakturace a doklady](https://podpora.shoptet.cz/fakturace/) [read] | Six document types; auto-generation on order-status change; numbering prefixes with date variables; ISDOC 6.0.2; QR payment codes; Pokladna receipt formats |
| `[P8]` | [Heureka XML feedy](https://podpora.shoptet.cz/heureka-xml-feedy/) [read] | Product feed URL; separate availability feed updating immediately; extended-feed contents; other comparison engines named in navigation |
| `[P9]` | [Export objednávek](https://podpora.shoptet.cz/export-objednavek/), [Shoptet Doplňky marketplace](https://doplnky.shoptet.cz/) [search] | Carrier add-ons (Balíky, Balíkobot, Zásilkovna+); order export location; accounting connectors (Money S3, ABRA Flexi, Kros) |

**Weakest items here**, worth re-reading before anything depends on them: the discount-mechanism
distinctness `[P2]`, the carrier/accounting list `[P9]`, and the 512-variant limit `[P5]` — all
from search summaries. Everything about the product model, sets, invoicing and feeds was read
directly.
