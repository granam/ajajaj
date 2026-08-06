# The product model

Decisions for the first programming task. Everything here is P0 — the atom of the shop, per
[priorities.md](priorities.md).

## Variants: the entity exists, the concept is hidden

**Decided:** product has a variants collection; **price and stock live only on the variant**; every
product gets one default variant created automatically. No option types, no selectors, no combination
generation.

### What the audit actually found

Four of the shop's product detail pages were opened (2026-08-05) — two face creams, plus the gift-set
category listing. **None has a variant selector.** Gift sets are sold as ordinary products with their
own product codes, not as compositions of other products. The sitemap indicates multi-packs (single
vs 10-pack sheet masks) are **separate products**, not variants of one.

So the shop has already made the modelling choice: **one sellable thing, one product.** This
closes the open question carried since `shoptet-audit.md`, which could not audit detail pages.

### Why build the entity anyway

Because the decision is not "do we need variants" but **"where do price and stock live"** — and that
is the expensive thing to change. `core-code-study.md` found five of seven cores put both on the
variant; Vendure and Medusa hold no money on the product at all.

Adding a variant entity later means migrating price and stock between tables *after* every read path,
API response and listener has been written against the old shape. Adding it now costs one table and
a join nobody sees.

```
product   name, code, description, media, terms
  └ variant   price, stock          ← always at least one
```

The API hides it entirely. `GET /products/1560` returns a price and a stock figure; a client cannot
tell whether a variant table exists. That stays true until option types arrive, at which point the
response grows a `variants` array rather than changing shape.

**What is explicitly not in P0:** option types, option values, combination generation, variant
selectors, per-variant media. Those are P3, and only if the catalogue ever needs them.

**The one rule that makes this safe:** a product without a variant must be unrepresentable. Spree
enforces exactly this with a `default_variant` validation, and it is the honest version — otherwise
the API can return a product with no price, and every consumer needs a null check for a state that
should not exist.

## Translations: separate table, two-level fallback, disclosed

Name and description are translatable, and so are slug and SEO copy — `core-code-study.md` found this
near-universal, with Shopware's product row carrying **no name column at all**.

**Storage:** a separate `product_translation` table keyed `(product_id, locale)`. Not a JSON column,
because we need `WHERE locale = 'cs' AND slug = ?` to use an index.

```
product               code, media, terms, variants
  └ product_translation   locale, name, slug, description, meta_*
```

### Locales form a tree

A `locale` row carries a **nullable `parent`**, so resolution is: *requested locale → its parent →
the global default*.

```
cs   (parent: none)
 └ sk            Slovak falls back to Czech
de-DE
 └ de-AT         Austrian German falls back to German
 └ de-CH
```

Copied from Shopware, whose schema comments describe exactly this — *"Child languages inheriting from
this parent language"*. Worth noting the resolution there is **two hops, not a recursive walk**:
`$value[$languageId] = $value[$fallback] ?? $value[SYSTEM]`. The schema is tree-shaped; the lookup is
not. We do the same — a grandparent is never consulted, which keeps the cost fixed and the behaviour
predictable.

Why model it now for markets we do not have: it is one nullable self-referencing FK, and the
relevant pairs are real ones. Slovak under Czech is a plausible next market where the fallback text
is genuinely acceptable; `de-AT`/`de-CH` under `de-DE` matters the moment Germany is split by country
for tax or carriers, and nobody wants the catalogue translated three times.

### Fallback is disclosed, not silent

**Decided: when a field falls back, the response says so.** For now in every response; later possibly
narrowed to authenticated admin requests on the storefront.

That order is deliberate. Adding a field to a published v1 response later is easy; **removing one is
a breaking change**. Starting broad and narrowing by audience keeps the option open, while starting
silent would mean either a breaking change or a second endpoint.

```json
{
  "name": "Krem kolagenowy",
  "description": "Hutný noční krém…",
  "_fallback": { "description": "cs" }
}
```

**Per field, not per resource.** The name may be genuinely Polish while the description fell back, so
a single resource-level `"locale": "cs"` would be a lie. Only fields that actually fell back appear
in `_fallback`; a fully translated resource omits the key entirely.

**Why disclose at all** — every core surveyed (Sylius, Saleor, Shopware) falls back silently, so this
is a deliberate divergence rather than an oversight:

- **A silent fallback makes untranslated content invisible.** A half-translated Polish catalogue
  looks *finished* — every product has a name. Nobody finds the gap until a Polish customer reads
  Czech. With disclosure, "which products are falling back" is a query, and an admin coverage screen
  is nearly free.
- **Feeds and integrations need it.** A Google Shopping feed for Poland shipping Czech titles is
  worse than shipping fewer products. Those consumers can only filter if the core tells them.
- **It lets the consumer decide.** Silent fallback makes that decision for every client, permanently.

### The indexer has to write it

This is the constraint that shapes the implementation. Shopware fills fallbacks **at index time** and
`fillFallbackTranslation` **overwrites in place** — `$names['pl']` becomes the Czech string with no
record that it was filled. The distinction is discarded before any query runs, which is precisely why
their storefront cannot report it.

So our indexer must write **both** the resolved value and the locale it came from:

```
name:        { cs: "…", pl: "…" }
name_locale: { cs: "cs", pl: "cs" }     ← pl fell back
```

One extra keyword field per translatable field. The information exists at index time for free; the
only question is whether it is thrown away. It is cheap now and impossible to reconstruct later
without a reindex.

**Known cost, accepted:** a parallel field per translatable field per locale. With name, slug,
description and SEO copy across three locales, that is roughly a dozen extra keyword fields per
document. Invisible until reindex time, so worth watching rather than assuming.

## Codes: generated by default, overridable always

**Decided:** the system generates a product code and a variant SKU when nobody supplies one, and
keeps whatever is supplied when someone does.

The two cases are genuinely different shops. A small shop should not have to invent identifiers
before it can sell anything — asking it to is friction with no payoff. A shop with an ERP, a supplier
feed or an existing Shoptet catalogue **already has** codes, and those are printed on invoices,
quoted in supplier email and shown to customers (the audit found the product code, `Kód: …`, on every product tile).
Inventing a competing number there would be actively harmful.

So the code is **always present, sometimes chosen**.

```php
$factory->create($price);                                  // 000001
$factory->create($price, code: '1560');                    // 1560
$factory->create($price, code: '1560', sku: '1560-50ML');  // distinct variant sku
```

**A single variant borrows the product code as its SKU**, so a one-variant product has one identifier
rather than two that must be kept in step. A deliberately added variant names its own.

### Why a sequence, and why generation is not in the entity

`nextval` is transaction-safe: it never returns the same value twice, even when the surrounding
transaction rolls back. `SELECT MAX(code) + 1` races the moment two requests create a product at the
same instant — and under worker mode concurrent requests are the normal case, not an edge one.

The visible cost is **gaps**: a rolled-back create burns its number. That is correct, and there is a
test asserting it — a code identifies a product, it does not count them.

Generation lives in `ProductFactory`, not in `Product::__construct`. An entity that reached for a
sequence would need a database connection, which is exactly the persistence leak the interface-first
rule exists to prevent — and it would make `new Product(...)` impossible in a unit test.

`CodeGenerator` is an interface because merchants have opinions about numbering. A shop with an
existing scheme replaces the implementation; nothing in the entity changes.

## Images: the seam now, one implementation

**Decided:** define `ImageStorage`, implement `LocalImageStorage` only. S3, R2 or anything else is a
new class plus configuration.

```php
interface ImageStorage
{
    public function store(ImageSource $source, ImagePath $path): StoredImage;
    public function remove(ImagePath $path): void;
    public function urlFor(ImagePath $path): string;
}
```

Per the interface-first rule in [CLAUDE.md](../CLAUDE.md), nothing type-hints the implementation.

**Why not S3 immediately:** production has no object storage configured, and the deployment currently
runs on a 4 GB LXC container (`deploy/README.md`). Building for a bucket that does not exist means
testing against a mock and discovering the real behaviour later anyway.

**Why not Flysystem in the contract:** it is a good library and may well end up *behind*
`LocalImageStorage` or `S3ImageStorage`. But its abstraction is **file-shaped**, and ours needs to be
**image-shaped** — derivatives (thumbnail, listing, detail, zoom), dimensions, and content hashing are
things the catalogue cares about and a filesystem does not. Wrapping Flysystem is a decision the
implementation can make; exposing it in the interface would make the core depend on its model of the
world.

### Two things to settle before writing it

**Derivatives are not an afterthought.** The audit found product tiles show an image at listing size
and detail pages at a larger one, so at least two renditions exist per image from day one. Whether
they are generated on upload or on first request is open — but the *interface* must be able to
express "the listing rendition of this image", or every caller ends up doing string manipulation on
paths, which welds the URL scheme into the API contract.

**A stored image is content-addressed, not name-addressed.** Two products uploading `cream.jpg` must
not collide, and re-uploading an identical file should not duplicate storage. This is cheap now and a
migration later.

## What this does not decide

- **Media beyond images.** Video and documents are plausible later; the interface is deliberately
  named `ImageStorage` rather than `MediaStorage` so it is not pre-generalised for a need that may
  never arrive.
- **Where derivatives are generated.** On upload (predictable cost, storage) or on demand (lazy,
  cacheable). Worth deciding with a real image pipeline in hand.
- **Gift sets as compositions.** The shop sells them as ordinary products today, so nothing forces
  the composition model now. Worth revisiting only if the admin audit shows they are maintained as
  sets behind the scenes — the platform's own add-on notably *cannot* offer variant choice within a
  set, which may be exactly why they are modelled flat.
