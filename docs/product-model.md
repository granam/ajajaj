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
