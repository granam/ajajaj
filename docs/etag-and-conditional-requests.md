# The ETag: what a validator would be worth, and what it would cost

**This API publishes no `ETag`, and will not until a shared cache exists to revalidate against
it. The measurement says compute outweighs transfer on every link a shopper is likely to be on,
so a validator computed *from the answer* — the only kind available today — cannot pay for
itself; and every cheaper validator needs schema this project does not have.** Compression comes
first: it is configured but never fires on the catalogue, and it saves 9× the bytes an ETag
would.

[docs/http-caching.md](http-caching.md) turned the old ETag off, deliberately leaving open what a
useful one would be. This document answers that, with numbers rather than argument, and closes
the question until one of two named preconditions changes.

## What was measured, and how

The previous document measured the header's *behaviour* — stable across requests, never honoured.
What it could not say is whether a validator is worth having, because that depends on whether
this API's cost is bytes or work. That is now measured.

Method, so it can be repeated rather than believed. The catalogue was seeded to 203 products —
the fixture set is 3, far too small to say anything. A booted kernel was then handed
`Request::create('/products?limit=N')` directly, under `APP_ENV=prod APP_DEBUG=0`, rather than
timing an HTTP round trip through the dev stack: the debug container and the profiler dominate
any timing taken that way, and they ship in neither environment the number is about. Median of
40 rounds after a warm-up request, so lazy service instantiation and Doctrine metadata are not
counted as request cost.

Two limits worth stating rather than discovering later, because they cut in opposite directions.

This measures **application** compute and excludes the HTTP layer and FrankenPHP's worker loop.
That is the right boundary for the question: a `304` answered by the application skips the
compute below and pays the layers above either way, so what is measured is exactly what a
validator could save.

It ran in the dev *image* with prod settings rather than the production image, because at the
time of writing the production image does not build at all
([#99](https://github.com/granam/ajajaj/issues/99)). Opcache and preloading would make compute
**smaller**, and that cuts against the conclusion rather than for it — so it is the number to
re-take once #99 is fixed. It does not change the decision today: the transfer column is
uncompressed, and fixing that ([#100](https://github.com/granam/ajajaj/issues/100)) shrinks
transfer by 9× while opcache shrinks compute by rather less than that. Both corrections applied,
compute still leads at every size measured. If a later measurement says otherwise, that is
precondition 2 below firing, which is what it is there for.

| Page size | Body | Compute (median) | `xxh3` over the rendered body |
|---|---|---|---|
| 1 | 442 B | 1.21 ms | 0.0005 ms |
| 24 | 9 407 B | 9.89 ms | 0.0011 ms |
| 100 | 40 111 B | 35.42 ms | 0.0028 ms |

Compute scales with the page — it is the pipeline, the source query, the batch resolvers and the
presenter, all of which run per product. The hash is free by comparison, four orders of magnitude
below the work.

**That ratio is the whole finding, and it is the opposite of what makes a body-hash ETag pay.**
The hash being cheap is not the point; it is cheap *and* it only exists after every millisecond
of the 9.89 has already been spent. A `304` built on it saves the bytes and none of the work.

## Transfer, against that compute

One 24-item page, at the measured sizes:

| Link | 9 407 B raw | 1 040 B gzipped |
|---|---|---|
| fibre / datacentre | 0.75 ms | 0.08 ms |
| home broadband | 3.76 ms | 0.42 ms |
| 4G typical | 9.41 ms | 1.04 ms |
| 3G / poor mobile | 75.26 ms | 8.32 ms |

Against 9.89 ms of compute, transfer is a rounding error on fibre, a third of the cost on home
broadband, and comparable only on typical 4G. **Only on a poor mobile link does transfer
dominate** — and that is precisely the case compression already answers, without a validator,
without a conditional request, and without a client changing anything.

### The finding that outranks the ETag question

**The catalogue is served uncompressed, and the cause is the vendor media type.** Verified
against the running stack:

```
$ curl -sD- -o/dev/null -H 'Accept-Encoding: gzip' 'http://localhost:19180/products?limit=24'
Content-Type: application/vnd.ajajaj.v1+json; charset=utf-8
Transfer-Encoding: chunked          # ← no Content-Encoding

$ curl -sD- -o/dev/null -H 'Accept-Encoding: gzip' 'http://localhost:19180/docs.json'
Content-Type: application/json; charset=utf-8
Content-Encoding: gzip
```

The body is 9 407 bytes on the wire where gzip sends 1 040 — a 9:1 ratio, because this JSON is
highly repetitive (the same member names, currency, and availability enum on every product).

**`encode zstd br gzip` is already in `frankenphp/Caddyfile`, so this is not a missing
directive.** Caddy's `encode` compresses only a default list of content types, and
`application/vnd.ajajaj.v1+json` is not on it while `application/json` is — which is why the
same server compresses its own documentation and not its catalogue. Asking for
`Accept: application/json` does not help either: the response is still labelled with the vendor
type, because that is the default format and the label is what Caddy matches on.

So the API's most deliberate decision about its media type — a vendor type carrying the version,
which [docs/http-caching.md](http-caching.md) and `CLAUDE.md` both argue for — silently turned
compression off for every response a shopper ever receives. That is worth knowing on its own,
independently of the ETag: it is the kind of cost that is invisible precisely because the header
that would show it is absent rather than wrong.

So the transfer half of the trade is being paid at nine times its necessary size, and the
remedy is one `match` clause on an `encode` directive rather than a validator, a
conditional-request path, and a dimension list that must not go stale. **A `304` saves 100 % of
a body that should be 11 % of its current size.** Compressing first also changes the arithmetic
for any future ETag: after compression, transfer on 4G is 1.04 ms against 9.89 ms of compute, so
the case for a body-hash validator gets *weaker*, not stronger.

That is [issue #100](https://github.com/granam/ajajaj/issues/100), and it is the item to do first.

## Why every cheaper validator is expensive here

A validator that saved *work* would have to be derivable before the work. The three candidates
the issue sketched were each checked against the schema that exists, not against the idea.

**`MAX(updated_at)` + count + parameters, Spree's shape.** Refused, on a fact rather than a
preference: **there is no `updated_at` column anywhere in this database.** Every table carries
`created_at` and nothing else —

```
$ SELECT table_name, column_name FROM information_schema.columns
    WHERE table_schema='public' AND column_name IN ('updated_at','created_at','version');
 product              | created_at
 product_translation  | created_at
 product_variant      | created_at
 …                    | created_at        (9 rows, all created_at)
```

So this is not a query away. It is a new column on every read-path table, written on every
update path that touches one, plus a migration — and then the validator still needs its own
query per request, and must fold in every dimension that varies the answer or two contexts
silently collide on one validator. That last failure leaks one client's page to another, which
is the most expensive kind of bug this project can ship.

**The projection's own watermark.** `product_projection` carries `valid_from` and `valid_until`
— a validity *window*, evaluated at read time — and **no watermark column**: its columns are
`variant_id, field, coordinates, product_id, numeric_value, text_value, valid_from,
valid_until`. So this too is a schema change rather than a free read. And it would still be
wrong in the direction that matters: it covers projected fields only, so a translation edit
changes the body and moves no watermark, and a client is told "not modified" about a body that
did change. A validator that is sometimes wrong is worse than none, because the failure is
silent and cached.

**Whatever the surrogate-key work produces.** Still the most promising, and still not here:
[docs/http-caching.md](http-caching.md) decision 5 emits tags from `ProductMatches::ids()`, and
a validator over that set would be nearly free at read time. But it does not exist yet, and
building a validator beside it now is exactly the fourth mechanism the issue warned about.

## Who answers `304`

Unchanged from the finding that opened this: **nobody**. `Response::isNotModified()` has no call
site in `src/` or in `vendor/api-platform/`, and Symfony's implementation — including RFC 7232
weak comparison — is correct and simply never reached.

The scope matters, because Symfony does call it in two places and both are ways this could
change: `CacheAttributeListener` fires for a controller carrying `#[Cache]` — which is what
`NoEtagIsPublishedTest` greps for — and `HttpCache` calls it when Symfony's own reverse proxy is
wired, which is one of the shapes precondition 1 below could take. So a validator becomes honest
by enabling one of those, not by writing a comparison of our own.

The decision is that it stays that way, and **when it changes, the shared cache answers, not the
application.** Both halves matter:

- **In the application**, a `304` still boots the kernel, runs the pipeline, and — for any
  validator we could actually build today — computes the answer in order to know what the
  validator is. It saves the bytes and none of the 9.89 ms. That is the same self-defeating
  shape as the body hash, arrived at from the other end.
- **In the shared cache**, revalidation happens between the cache and the origin, and most
  clients never reach PHP at all. That is where a validator earns something, and it is the
  Souin work [docs/http-caching.md](http-caching.md) already decided on.

Which is why this is sequenced after that cache rather than before it: until something in front
of the application can hold a response, a validator has nowhere to be useful.

## The decision

**No `ETag`.** Not the body hash restored, and not a cheap one invented for the purpose. The
configuration key stays `false` and `tests/Api/NoEtagIsPublishedTest.php` keeps the absence
deliberate.

This is a decision with a stated expiry, not a permanent refusal. It should be reopened when
**either** precondition is met:

1. **The shared cache exists** (Souin, decision 3 of `http-caching.md`) **and** the surrogate-key
   emitter exists (decision 5). Together they supply both a place for revalidation to happen and
   a set to validate against, so the validator is nearly free and the `304` is answered before
   PHP. Neither is worth building for the ETag alone; both are already decided on their own
   merits.
2. **A measurement on real traffic contradicts the one above** — a client population on links
   where transfer dominates compute even after compression. The table above is this workstation
   against a 203-product catalogue; it is the right shape but it is not production. If real
   clients are mobile-heavy and pages grow, the arithmetic moves, and the body-hash version can
   be restored on its own merits at any time. That path stays open, which is why nothing here
   forecloses it.

**Compression is not part of that wait.** It is unconditional, it is larger than anything an
ETag would deliver, and it needs neither a cache nor a tag emitter.

## Summary

| Question | Decision |
|---|---|
| Publish an `ETag`? | **No** — `cache_headers.etag: false` stays, and a test keeps it deliberate |
| Why not the body hash? | Compute is 9.89 ms against 0.75–3.76 ms of transfer on typical links; a validator derived from the answer saves bytes and no work |
| Why not a cheap pre-computed one? | No `updated_at` exists on any table, and `product_projection` has no watermark — each is a migration, and the projection one is silently wrong for translation edits |
| Who answers `304`? | **Nobody today.** When one does, the **shared cache**, not the application — in the application a `304` still pays the full compute |
| What is folded into a future validator? | The `PipelineCacheKey` dimensions, unchanged — a validator that omits one serves one context's body to another |
| What is worth doing instead, now? | **Compress responses.** 9 407 B → 1 040 B, no validator, no conditional path, no client change |
| When is this reopened? | When Souin **and** the surrogate-key emitter exist, or when traffic shows transfer dominating after compression |

## What this does not decide

- **How the compressible-type list is written** — matching the vendor type by suffix, by an
  explicit list, or by dropping the label's uniqueness. Named here as the finding that outranks
  the ETag; it wants its own issue, and the answer interacts with the media-type decision rather
  than being a Caddy detail.
- **Whether a `304` should ever be answered by the application** for a *write*-adjacent
  conditional request (`If-Match` on `PATCH`, optimistic concurrency). That is a different
  question with a different answer — it is about correctness, not efficiency, and nothing here
  argues against it.
- **The `Vary` list a validator would have to agree with.** It is `PipelineCacheKey`'s dimension
  list either way, and that is settled where the key is.
