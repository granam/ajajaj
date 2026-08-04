# Audit of the shop on Shoptet

> **How to read this.** Shoptet is studied here as an example of a rich e-commerce environment,
> not as a specification to copy. "Migration" and "cutover" below mean a shop moving onto this
> core from such a platform, and a "migration blocker" is a have-to requirement: something a shop
> of this kind cannot run without.

The gating task from the README: turn the live shop into the tiered feature list. This is the
**storefront half only**. The admin half — the decisive one — is not done and could not be done
here; see "What is missing and why" at the end before treating any of this as the scope decision.

Everything below was observed on the live storefront on 2026-08-04, not inferred from the README.

**Provenance.** These are observations of live pages, not documentation, so they carry a different
kind of uncertainty: the pages were read through a fetch-and-summarise tool rather than a browser,
so **counts and exact labels may be imprecise, and anything requiring interaction (applying a
filter, opening a variant selector, logging in) was not exercised.** The pages observed are listed
at the end. A live storefront also changes — stock counts and promotions especially — so treat
specific numbers as a snapshot of that date.

## Confirmed: the catalogue model

The README's central claim about faceting is **verified, and it is stronger than stated**.

Category pages (e.g. face creams) carry a sidebar with these facets, all combinable:

| Facet | Control | Counts shown | Notes |
|---|---|---|---|
| Price | Range slider | — | Min/max inputs alongside the slider |
| Availability | Checkbox — "Na skladě" | Yes | Single boolean, not a stock-level range |
| Flags | Checkboxes — six marketing flags | Yes | Sale and new among them, see below |
| Active ingredient | Checkboxes — about twenty values | Yes | One count per ingredient |
| Skin type | Checkboxes — 6 values | Yes | Dry, oily, problematic, combination, sensitive, normal |
| Brand | Checkboxes — about twenty values | Yes | One count per brand |

Sorting: recommended, cheapest, most expensive, best-selling, alphabetical.
Paging: numbered pages with a configurable page size, plus an incremental "load more".

**Facets combine freely across axes.** Observed on the collagen listing `[T3]`: while browsing an
ingredient category, the sidebar still offers *other* ingredients, plus skin type and brand. So a
customer can hold collagen + hyaluronic acid + sensitive skin + a brand simultaneously.

One caveat on strength of evidence: what was observed is that the **controls are offered together**
on one page. Filters were not actually applied, so "combines freely" is inferred from the UI
rather than demonstrated by running a combined query. The inference is a safe one — offering a
control that cannot be used would be odd — but it is an inference.

**Every facet shows a live product count.** That is a harder requirement than the facets
themselves: counts must reflect the currently-applied filter set, which is aggregation-shaped
work, not a `WHERE` clause. It confirms the README's Elasticsearch-first decision — this is
exactly the behaviour that a SQL `LIKE` bolt-on cannot deliver.

### The same taxonomy is both navigation and facet

The active-ingredients page is a **navigation page** listing every ingredient sub-page, *and*
it lists products with the full filter sidebar, over several pages. Collagen is a category page
with its own breadcrumb (home, active ingredients, collagen), its own editorial title, and its
own URL — while "collagen" is *also* a checkbox facet on every other category page.

This is the single most important structural finding for our model. Ingredient is simultaneously:

- a **browsable, addressable category** with SEO-relevant URL, breadcrumb and editorial copy, and
- a **facet value** applied on top of any other category.

A model that treats taxonomies and parameters as separate kinds of thing cannot express this
without duplicating the ingredient list in both. It maps directly onto the survey's Spree finding
(option types vs properties vs taxonomies) — but it says something more specific: for us, one
concept must be able to *play both roles* rather than being filed permanently as one or the other.
Whatever we build, the ingredient list must be defined once.

### Product-type axis is a third tree

Breadcrumbs on the face-cream listing run home, product type, face creams. So there are at
least three independent hierarchies live today: **product type**, **skin type**, **active
ingredient** — plus **brand** (`/znacka/`, one page per brand). Each is navigable and each is a
facet.

## Confirmed: pricing and merchandising

- **Multi-currency** — a switcher between three currencies in the header, as the README states.
- **Free shipping above a threshold** — confirmed, messaged on the storefront.
- **Discounts** — product tiles show a struck-through original price plus a percentage badge.
  A permanent sale section exists.
- **Six marketing flags**, not one, sale and new among them. They are filterable, so they are
  catalogue data, not template decoration. Our model needs an extensible product-flag concept;
  hardcoding "is on sale" and "is new" would already be wrong on day one.
- **Product tile** shows: image, name, price, `Skladem` stock text, product code (`Kód: …`),
  quantity stepper and add-to-cart directly from the listing.

**Add-to-cart from the listing tile, with a quantity stepper**, is worth calling out — it means
the listing endpoint must return everything needed to purchase, not just display. That shapes the
catalogue API's response contract.

## Corrections to assumptions

Two things differ from what the README assumes. Both are storefront-only observations and both
need admin confirmation, but they matter enough to record now.

### 1. The B2B section shows no gate — but that proves less than it seems

> **Resolved: the conclusion here was wrong.** This section originally concluded that the shop's
> B2B is "marketing, not a system", and therefore that group pricing might not be a migration
> blocker. The customer has since confirmed the paid **Velkoobchod** add-on is active (see
> `shop-addons.md`), so B2B group pricing **is** a migration blocker. The *observations*
> below stand — open prices to anonymous visitors simply mean group pricing applies after login.

What the B2B section shows to an anonymous visitor:

- no eligibility gate,
- no described verification or approval process,
- **prices fully visible**,
- no separate price list, minimum order or tiered discount visible.

The unsound step was reading that as *absence of the feature*. Shoptet supports customer groups
with their own price lists, `Vyžaduje autorizaci` manual approval for wholesale registration, and
a wholesale-group flag — all behind the paid **Velkoobchod** add-on. A correctly configured
wholesale group would look exactly like this to a logged-out visitor, because its pricing only
applies after login.

So the question is unchanged but now precise, and it must not be pre-judged: **does the shop
have the Velkoobchod add-on with a configured wholesale group?** Admin-only, and it decides
whether group pricing is have-to or should-have.

The commercetools scoped-price recommendation from the survey is unaffected either way — it earns
its place on multi-currency and validity-window grounds alone.

### 2. No customer reviews visible on listings

> **Resolved.** Product tiles show no rating stars, and the mechanism turned out to be neither
> native Shoptet ratings nor Heureka: the shop uses a third-party **verified-review
> service** (see `shop-addons.md`). Its reviews are stated to be the shop's
> property, and they carry Google/Microsoft rich-result stars — an SEO asset that must survive
> cutover. Migration means re-pointing the integration and preserving the collected reviews.

## Not observed, and not concluded

- **Variants with per-variant price and stock** — no variant selector appeared on the tiles
  examined. The README asserts variants; product detail pages were not audited. Not a
  contradiction, just unverified. (Platform-side, Shoptet supports up to 512 variants per product
  with independent price and stock — see `shoptet-platform-features.md`.)
- **Gift sets** — a `dárkové sady` category is implied by the README but its composition
  behaviour (a product made of other products) cannot be seen from a listing. Platform-side this
  is the paid *Sady produktů* add-on, and it **cannot offer variant choice at order time** — a
  constraint worth checking against how the shop actually sells sets.
- **Language** — storefront is Czech-only today, consistent with PL/DE being a later market.
- Social login with a **Czech identity provider** is offered `[T1]`. Small, but it is an
  integration the new core must either replicate or consciously drop.

## Pages observed

All fetched 2026-08-04 via a fetch-and-summarise tool, not a browser; no interaction, no login.

| # | Page | Used for |
|---|---|---|
| `[T1]` | The home page | Navigation structure (product type, skin type, active ingredient, brands); currency switcher; sale section; free-shipping threshold; Czech social login; newsletter; the B2B section's existence |
| `[T2]` | The face-cream category listing | The full facet sidebar with counts; six marketing flags; sorting options; pagination and page size; product-tile contents incl. quantity stepper; product-type breadcrumb |
| `[T3]` | The collagen ingredient listing | Cross-axis facet availability; the ingredient breadcrumb and editorial title |
| `[T4]` | The active-ingredients page | That it is both a navigation page listing every ingredient sub-page **and** a product listing |
| `[T5]` | `/sitemap.xml` | The real category URL structure and the brand pages under `/znacka/` |
| `[T6]` | The B2B section | The B2B section as seen by an anonymous visitor: no gate, no stated verification, prices visible |

**Not observed at all**, and therefore not concluded on: any product detail page, the cart or
checkout, a logged-in session, and the admin. The variant and gift-set questions above are open
precisely because product detail pages were never opened.

## What is missing and why

**The admin has not been audited, and it cannot be from here — it is authenticated and I have no
credentials.** The README is explicit that this is where the decisive half lives, and it is
exactly the half that decides "have-to":

- invoicing and accounting handover
- Heureka / Zboží.cz / Google Shopping feeds
- e-mail templates
- exports
- package tracking and carrier integrations
- EET/receipts
- the real B2B configuration (see correction 1)
- payment and shipping method configuration

**Therefore the tiered feature list is not produced by this document and no scope is committed.**
Producing it needs one of:

1. **Admin access** — a walkthrough, or screenshots of the admin's main sections. Highest fidelity
   and the only way to see configuration that has no storefront trace.
2. **Shoptet REST API access** — the API has rate limits (max 3 concurrent connections per token;
   most list endpoints paged, with async gzipped snapshot variants for large pulls). With a token,
   the catalogue, orders and discount structures become directly inspectable — which would settle
   variants, gift sets, customer groups and quantity discounts precisely.

Two traps, verified against the API, apply to any migration or reconciliation and are written
down here so they are not rediscovered: **historical purchase prices are not recoverable**
(Shoptet stores only the current one, overwritten on re-stock), and **quantity discounts appear
as a `priceRatio` coefficient** on the unit price rather than as a discount line — with `priceRatio` also carrying
percentage coupons and loyalty discounts, so attribution needs cross-checking against
`/api/quantity-discounts`.

The API route would also directly answer the faceting question at data level: whether ingredient
and skin type are Shoptet *parameters*, *categories*, or both — which is precisely the ambiguity
the storefront left open above.
