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

### Verdict

Take **Vendure's shape with Shopware's flag vocabulary**:

1. **One term table** holding "collagen", grouped, with the group carrying `filterable`,
   `visible_on_detail` and `drives_variants` booleans. Do **not** model property/option/facet as
   separate entities — the distinction is behavioural, and every core that made it structural cannot
   express our requirement.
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
on OpenSearch: facets belong in the index, and Postgres stays normalised.

## Translations: separate table, and translate the slug

Near-universal across the cores: a separate `*_translation` table keyed `(entity_id, locale)`.
Shopware's product row has **no name column at all**. Saleor and Vendure additionally **translate the
slug**.

**Verdict:** separate translation table; translate slug and SEO copy, not just the name — `/kolagen`
now, `/kollagen` for DE later. **Translate attribute-value labels too**, or the CZ facet labels are
stuck. Do not use a JSON column: we want `WHERE locale = 'cs' AND slug = ?` to use an index.

**Not checked** (stated rather than guessed): Saleor/Spree stock tables, Medusa pricing and
translation storage, Shopware's inheritance resolver, and any core's facet query/indexing code —
that is Axis 4's job.
