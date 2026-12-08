# HTTP caching: what a shared cache may store, and what evicts it

**The anonymous catalogue becomes cacheable by a shared cache; the cache lives in the app's own
Caddy, not in a new Varnish container; and what evicts an entry is a tag emitted by the read
path, not a purger wired to Doctrine.**

This document argues that from what the surveyed cores actually do. The short version of the
starting position is that we had no position at all — the current headers were never chosen.

## What we send today, and why nobody decided it

Verified against the running stack, not inferred:

```
$ curl -sD- -o/dev/null http://localhost:19080/products
Cache-Control: no-cache, private
Etag: "6da76542faad779e"
Vary: Accept, Content-Type, Accept-Language, Authorization, Origin
```

`no-cache, private` means **no shared cache may store this response, ever**. The catalogue is
anonymous, read-only, and identical for every shopper in a locale and currency — the most
cacheable thing this API will ever serve — and it is marked uncacheable.

**Nothing in `src/` sets that header.** It is Symfony's fallback for a response that never had
`Cache-Control` set at all, and the framework says so in as many words
(`vendor/symfony/http-foundation/ResponseHeaderBag.php`):

```php
protected function computeCacheControlValue(): string
{
    if (!$this->cacheControl) {
        ...
        // conservative by default
        return 'no-cache, private';
    }
```

So the header is not a decision that has aged badly. It is the framework's answer to silence,
and it is applied to everything indiscriminately — `/health`, a 404, and the catalogue all
carry it. That is the difference between a default and a choice, and it is why this document
exists rather than a one-line config change.

### The ETag is emitted and never read

A second finding, not in the issue, and pure cost. **Since fixed** — decision 3 below is
implemented and no response carries an `ETag` any more; what follows is what was measured before
that, and the reason the key is off:

```
$ curl -sD- -o/dev/null -H 'If-None-Match: "aab43822175ac2dd"' 'http://localhost:19080/products?limit=1'
HTTP/1.1 200 OK
Etag: "aab43822175ac2dd"
```

The ETag is **stable across requests** — so it is a valid validator — but a conditional
request gets `200`, not `304`. Nothing calls `Response::isNotModified()`; grep for it across
`vendor/api-platform/` and `src/` returns nothing. Symfony implements the comparison correctly,
including RFC 7232's weak-comparison rule; it is simply never invoked. Emitting a validator and
consuming one are two jobs, and only the first is wired.

So today the ETag costs a full render *and* a full transfer, and buys nothing. It is the
cache-control story in miniature: machinery present, contract absent.

**Which does not make it cheap to fix** — see decision 3. Wiring up the consumer half is small;
deciding what the validator should *be* is not, because the one we have is hashed from the
answer itself and so can only ever save bytes, never work.

### API Platform's purger is installed, unwired, and would not fit anyway

`api-platform/http-cache` **is** present in `vendor/`, and not incidentally: it is a hard
`require: ^4.3` of `api-platform/symfony`, so it cannot be removed while API Platform is here.
Nothing configures it, though — `http_cache` appears nowhere in
`config/packages/api_platform.yaml`, and the bundle's `invalidation.urls`/`scoped_clients` both
default to `[]`.

So the three purgers the configuration advertises — `varnish.ban`, `varnish.xkey`, `souin`
(named in `vendor/api-platform/symfony/Bundle/DependencyInjection/Configuration.php`) — are a
switch nobody has thrown, not a package nobody has installed.

**The purgers themselves are fine; the thing that feeds them is not.** `SouinPurger` extends
`SurrogateKeysPurger` and does nothing but send `Surrogate-Key` headers over HTTP — no ORM, no
IRIs, engine-agnostic. What computes the keys is
`ApiPlatform\Symfony\Doctrine\EventListener\PurgeHttpCacheListener`, and its imports name
the coupling:

```php
use Doctrine\ORM\Event\OnFlushEventArgs;
use ApiPlatform\Metadata\IriConverterInterface;
```

It derives tags from **entity IRIs** on a **Doctrine flush**. This core publishes DTOs rather
than entities (`CLAUDE.md`, "providers and DTOs, not entity-as-resource"), so there is no IRI
for a `ProductResource`; and it reads `ProductSource`, which is deliberately free of Doctrine
types so it can become OpenSearch. A tag source that only fires on an ORM flush is exactly the
seam-breaking shortcut `docs/data-sources.md` refuses elsewhere.

That is not an argument against tag-based invalidation, nor against these purgers — the
transport half is reusable. It is an argument that **we compute the tags ourselves**, which,
per the survey below, is what the one core that does this well already does.

## What the surveyed cores actually do

The cores in `reference/` split cleanly in two, and the split is more informative than any
single implementation.

### Sylius ships nothing, and that is a finding

`FOSHttpCacheBundle` is the reference implementation of tag-based HTTP caching in PHP, and
Sylius 2.3 **does not depend on it** — `fos/http-cache` appears in no section of its
`composer.json`, neither `require`, `require-dev`, `suggest` nor `conflict`. (`friendsofsymfony`
does appear in `UPGRADE-2.0.md`, but only ever as `friendsofsymfony/rest-bundle`.)

Nor does anything else: no call site for `setSharedMaxAge`, `setMaxAge`, `setEtag` or
`isNotModified` anywhere in `src/`, no `.vcl` file, no `varnish` service in its compose files,
and no `cache_headers` key in its API Platform configuration. `setPublic` does occur, but only
as Symfony's `Definition::setPublic()` in DI compiler passes — a different method entirely.

Whatever `Cache-Control` a Sylius shop emits is therefore Symfony's default — the same
`no-cache, private` we are sending — and HTTP caching is entirely the integrator's job.

This is worth stating plainly because Sylius is the core closest to us in stack and idiom. Its
silence is not an endorsement of that silence; it is a mature project leaving a hard problem
to the deployment. We are the deployment as well as the core, so we cannot.

### Shopware is the only full implementation, and it is the one to learn from

Shopware 6 ships the whole stack: a `HttpCacheKernel` subclassing Symfony's `HttpCache`, a
tag-aware `CacheStore`, a context-hash cookie, delayed tag invalidation, and pluggable
Varnish/Fastly gateways. Four things in it decide our design.

**1. The cache key is a hash of named dimensions, not of the request.** The URL-level key is
only `uri | app-salt | sw-cache-hash` (`HttpCacheKeyGenerator::generate()`). Everything that
varies the response is folded into that one cookie, and `CacheHeadersService::buildCacheHash()`
enumerates exactly what goes in:

```php
$parts = [
    HttpCacheCookieEvent::RULE_IDS        => $ruleIds,
    HttpCacheCookieEvent::VERSION_ID      => $context->getVersionId(),
    HttpCacheCookieEvent::CURRENCY_ID     => $context->getCurrencyId(),
    HttpCacheCookieEvent::TAX_STATE       => $context->getTaxState(),
    HttpCacheCookieEvent::LOGGED_IN_STATE => $context->getCustomer() ? 'logged-in' : 'not-logged-in',
];
```

Note what is absent: **no customer id, and no customer group id.** Group pricing reaches the
key indirectly, as *rule ids*, and being logged in is a boolean rather than an identity — so
every logged-in customer with the same rule set shares one entry. The key names the
*dimensions that change the answer*, not the requester.

One dimension is added conditionally, and the condition is the useful part:

```php
// Storefront language is already encoded in the resolved domain URL, while Store API
// can serve different languages for the same URL through the sw-language-id header.
if ($this->isStoreApi($request)) {
    $parts[HttpCacheCookieEvent::LANGUAGE_ID] = $context->getLanguageId();
}
```

**A dimension already encoded in the URL is not put in the key again.** That is the same
reasoning that lets our currency ride along for free below, arrived at independently by the
core with the most production mileage on it.

**2. It refuses to key on dimensions the request does not use.** `isCacheHashRequired()`
returns false for an anonymous, empty-cart, default-currency request, and the cookie is then
actively deleted. That whole class of traffic — the storefront's overwhelming majority —
shares a single entry with no cookie at all. Fragmentation is opt-in, per request.

**3. Tag emission is storage-agnostic; only invalidation touches SQL.** This is the answer to
the question the issue raised about a non-SQL source. Tags are added by the *route*, before or
while it loads data:

```php
// ProductListingRoute
$this->cacheTagCollector->addTag(self::buildName($categoryId));   // product-listing-<categoryId>
```

`CacheTagCollector` depends on a `RequestStack` and an `EventDispatcherInterface` and nothing
else — no DAL, no Doctrine, no connection. Shopware already runs listings through
Elasticsearch in production down this exact path. What *is* SQL-coupled is the write side:
`CacheInvalidationSubscriber::invalidateProduct()` runs raw DBAL queries against
`product_category_tree` and `product_stream_mapping` to turn a changed product id into the
tags to purge.

The lesson transfers directly: **the read path can declare what a response was built from
without knowing what answered it.** Emission belongs to the caller; only invalidation needs to
know the storage.

**4. Its invalidation is deliberately coarse, and it documents where it gives up.** A product
write purges `product-listing-<categoryId>` for every category in the denormalised tree, plus
the detail page and any dynamic product group. One tag covers *all* pages, filter states and
sort orders of a category. Free-text search results get no tag at all and expire on TTL.

So even the most complete implementation in the survey does not track "every listing this
product appears in" precisely. It tracks a bounded over-approximation and lets the rest go
stale within a TTL. Anyone designing this from first principles will try to be exact; the one
core that has run it in production for years chose not to.

Its defaults, for calibration (`shopware.yaml`): storefront `public, max-age=0,
must-revalidate, s-maxage=7200`; Store API `public, max-age=0, s-maxage=1800,
stale-while-revalidate=86400, stale-if-error=7200`.

**Read those as a direction of travel rather than settled numbers.** They sit under a
`# Cache policies (feature flag CACHE_REWORK)` comment, and `buildCacheHash()` branches on the
same flag — the whole area is mid-refactor, with the old and new paths both in the tree. Which
is itself worth knowing: the one core that has run this longest is still moving its cache key
from observed state towards declared, which is the direction
`docs/determinism-and-activation.md` already argued for.

### The JS-era cores mostly do not cache, and one of them cannot

Medusa and Saleor emit **zero** cache directives on any public API response — not one
`Cache-Control` line between them outside SSE streams and static asset servers. Vendure sets
them only on binary assets (`public, max-age=15552000` from `AssetServerPlugin`) and never on
its GraphQL API. None of the three ships a reverse proxy in its stack, and none has a document
taking a position: the topic is not deferred to a CDN so much as **absent**.

Saleor's case is structural rather than an omission. Its GraphQL endpoint answers queries over
POST only: a GET either renders the playground or returns `HttpResponseNotAllowed`, depending on
`PLAYGROUND_ENABLED` (`saleor/graphql/views.py`) — and neither is a cacheable API response.
There are no automatic persisted queries, no `@cacheControl` directive and no Apollo
response-cache plugin. A POST body is not a cache key
any shared cache will use, so Saleor is **uncacheable by construction** and has done nothing
about it. Vendure's Apollo configuration is likewise free of persisted queries.

All three substitute an **application-level** key-value cache with tag invalidation — Medusa's
Caching Module (feature-flagged off by default), Saleor's Django/Valkey cache (used for
tokens, JWKS, tax lookups and introspection, not catalogue data), Vendure's `CacheService`
with `invalidateTags()`. Better invalidation than TTL, but it lives inside the application and
does nothing for traffic that never reaches it.

This matters to us as calibration, not as a model. Those three assume a JavaScript storefront
doing SSR/ISR and holding its own cache — Medusa's documentation says so outright, recommending
a subscriber that calls a Next.js revalidation endpoint on `product.updated`. **We publish an
API and do not own a storefront**, so we cannot push the problem to a layer we do not ship.

### Spree is the closest prior art, and it is a REST API like ours

The one core with a real, deliberate HTTP caching layer on its *API* is Spree — headless in
this clone, with a documented policy in
`spree/spree/api/app/controllers/concerns/spree/api/v3/http_caching.rb`:

```ruby
      # Strategy:
      # - Guest users: Public HTTP caching with CDN support (5-15 min TTL)
      # - Authenticated users: Private, no-store (no caching)
      #
      # Uses ETag and Last-Modified headers for cache validation.
```

Guests get `public, max-age=300, stale-while-revalidate=30`, an ETag, a `Last-Modified`, and a
real `304` via Rails' `stale?`/`request.fresh?`. Authenticated callers get `private, no-store`.
The `Vary` list is `Accept, x-spree-currency, x-spree-locale, x-spree-channel`, and the reason
is written down beside it:

> "X-Spree-Channel is included because the resolved channel changes the serialized body (price
> hiding + channel-scoped visibility), so a shared cache must not serve one channel's guest
> response to another channel."

That is exactly our problem stated in someone else's vocabulary — a dimension that changes
resolved prices must be in the key or the cache leaks across it.

Its weakness is the half we should not copy: invalidation is **content-addressed keys plus
TTL, with no purge path at all**. Collection ETags are built from `MAX(updated_at)`, a row
count and the query parameters, so a write changes the key and the old entry simply ages out.
There is no surrogate key, no BAN, no `Cache-Tag`. Freshness is bounded by five minutes.

## The decisions

### 1. The three Varnish ideas, separated — and ESI is out

The word "Varnish" carries three separable ideas, and this core needs a different answer for
each:

| Idea | Decision |
|---|---|
| A shared cache storing full responses keyed by URL + `Vary` | **In.** Needs only honest `Cache-Control`, which we do not currently send. |
| Explicit invalidation — surrogate keys, `BAN`/`PURGE`/`xkey` | **In, but later.** Plain HTTP does not give it and it is the expensive half. |
| Edge composition (ESI) | **Out, permanently.** |

**ESI is out because we are an API.** ESI assembles an HTML page from separately-cached
fragments; Shopware uses it for a storefront header and footer (`render_esi` in
`base.html.twig`). We publish JSON to a client that composes its own page. A JSON body has no
fragment boundary a proxy could fill, and inventing one would mean publishing a second,
proxy-shaped representation beside the real contract.

Recorded explicitly so it is not re-raised: whoever reads a Varnish tutorial next will find ESI
in it, and the reason it does not apply here is a property of being an API, not a judgement
about ESI.

### 2. `Cache-Control` on the anonymous catalogue changes

The catalogue endpoints stop sending `no-cache, private` and start sending, for an
unauthenticated request:

```
Cache-Control: public, max-age=0, s-maxage=<ttl>, stale-while-revalidate=<swr>, stale-if-error=<sie>
```

- **`public`** — a shared cache may store it. This is the whole change.
- **`max-age=0`** — the *browser* revalidates every time. A shopper must not hold a stale price
  in a private cache we cannot reach; the shared cache is the one doing the work. Both Shopware
  and Spree land here.
- **`s-maxage`** — the shared cache's TTL, and the only freshness bound before invalidation
  exists. Shopware's storefront default is 7200 s and its Store API 1800 s; Spree uses 300 s.
  **Start at 300 s**, matching the most conservative of the three, because we begin with no
  purge path at all — five minutes is what a merchant can be told without qualification.
- **`stale-while-revalidate`** and **`stale-if-error`** — serve a slightly stale body while
  refreshing, and keep serving during an outage. Cheap insurance, and the reason to publish
  them from the start rather than adding them once a cache exists.

**The flat part is config; the conditional part is not.** `AddHeadersProcessor` — in the
`api-platform/http-cache` package already sitting in `vendor/` — reads `public`, `max_age`,
`shared_max_age`, `stale_while_revalidate`, `stale_if_error`, `etag` and `vary` from the same
`cache_headers` block that already carries our `vary` list. It is demonstrably running: it is
what puts the `Etag` on today's responses, `etag` defaulting to `true` in the bundle
(`ApiPlatformExtension::registerCommonConfiguration()`), which is why we have a validator nobody
asked for. So the TTLs are additions to `config/packages/api_platform.yaml`.

**But that processor reads static per-resource configuration and has no request-conditional
branch**, so the guest/authenticated split needs code, and so does anything keyed on a
per-request dimension (decision 5). Expect item 1 of the closing list to be config *plus* a
listener, not config alone.

**`Vary: Accept` does not come from that config, and cannot be removed through it.** It is
hardcoded in `vendor/api-platform/state/Util/HttpResponseHeadersTrait.php`, in the same array as
the `X-Content-Type-Options` and `X-Frame-Options` that also appear on every response:

```php
$headers = [
    'Vary' => 'Accept',
    'X-Content-Type-Options' => 'nosniff',
    'X-Frame-Options' => 'deny',
];
```

The bundle *does* also default `cache_headers.vary` to `['Accept']`, but that fallback fires
only when the key is unset, and ours sets it. Worth knowing before decision 5's change to the
`vary` list: `Authorization` is ours to drop, `Accept` is not — and `Accept` is correct anyway,
since this API negotiates its version through it.

**An authenticated request keeps `private, no-store`.** Both the guest/authenticated split and
its spelling come from Spree. When this was first written the core had no authentication at all,
so the argument was anticipatory: build the split before the first authenticated response
exists, or it is stored in a shared cache the moment it appears. Bearer-token authentication has
since landed (`config/packages/security.yaml`, [auth.md](auth.md)), so that response exists
today and the split is owed rather than foreseen.

The firewall is also what makes it expressible. It is `lazy`, so a token is resolved only when
something asks who is asking — which means "was this request authenticated" is a question a
listener can answer per request, and answering it per request is exactly what
`AddHeadersProcessor` cannot do from static per-resource configuration.

**`/health` is exempt and gets `no-store`.** It is a liveness probe for Docker and Kubernetes
(`UnversionedRoute::DEFAULT`), and a cached health check is a lie about the process that
answers it. Today it receives the same blanket `no-cache, private` as everything else, which
happens to be safe — but by accident, which is precisely the state this document ends.

### 3. Turn the ETag off, and decide separately what one should be

**Off first.** The validator is real — stable across requests, so a client could rely on it —
but nothing honours it, and it is not cheap: `AddHeadersProcessor` computes
`hash('xxh3', (string) $content)` from the **fully rendered body**, then sends that body anyway.
So the API pays to publish a promise it does not keep, and a well-behaved client that
revalidates gets a full transfer for its trouble.

Disabling is one key (`cache_headers.etag: false`), reversible, and settles nothing.

**Since settled, in [docs/etag-and-conditional-requests.md](etag-and-conditional-requests.md):
there is no ETag, and the question reopens only when the shared cache and the tag emitter below
both exist.** The measurement it asked for says compute dominates transfer at every page size
served, so a validator derived from the answer cannot pay for itself; and the two cheaper
candidates each need a column no table has. What follows is the argument that sent it there.

**What a useful ETag is, is a genuinely open question, and bundling it here would answer it by
accident.** As a correctness mechanism the body hash is fine — it cannot disagree with what was
sent. As an efficiency mechanism it is self-defeating: everything expensive has already happened
by the time the validator exists, so a `304` saves bytes and no work. Whether that trade is
worth making depends on whether transfer or compute is the bottleneck, which is a measurement
this project has not taken.

There is also a sequencing argument for waiting. A cheaper validator has to be derived from
something known *before* the answer — and it must fold in every dimension that varies the
response, or two contexts share a validator and a client is told "not modified" about a body it
has never seen, silently. That is the same dimension list as the cache key below, and the tag
work in decision 6 produces a third candidate. Deciding this first means inventing a mechanism
and then reconciling it with two others.

Spree derives its collection validator from `MAX(updated_at)` plus a count and the query
parameters, and folds currency, locale and channel into it — an existence proof that the cheap
version is possible, and a reminder of how much has to go into the key. Shopware answers
conditional requests through Symfony's `HttpCache` rather than in the application, which is the
other half of the question: *who* answers `304` matters as much as what the validator is.

### 4. Where the cache lives: the app's own Caddy, not a new Varnish container

**The shared cache is an HTTP cache module in the FrankenPHP container's own Caddy (Souin), not
a Varnish container, not the host Caddy, and not Valkey.**

The deployment decides this more than the technology does, and there are **two** Caddies in the
path — a distinction that turns out to settle the question:

- **The host Caddy** (`deploy/Caddyfile.ajajaj.drdplus.info`, removed with the stage server on
  2026-12-08) owned 80/443 on the server and
  proxied to the app on loopback. It was **Caddy v1**, and its own comment said so: *"v1 is long
  EOL, but upgrading it means rewriting every existing site — a separate, deliberate project."*
  Souin is a Caddy **v2** module, so it cannot go there at all. That Caddy is also shared with
  the other sites on the box, which makes it the wrong home for this application's cache anyway.
- **The app's own Caddy** (`frankenphp/Caddyfile`) — which is what FrankenPHP is, Caddy v2 with
  a PHP module. This is where the cache goes.

That the cache sits *inside* the app container rather than in front of it is a real limitation,
and worth stating rather than discovering: a hit still costs a container hop and a Caddy
request. What it skips is the PHP kernel boot, the pipeline and the database query — which is
where the cost actually is. It also means the cache dies with a container restart and is not
shared between replicas. Both are acceptable now, and both are why a genuine front cache stays
on the table for later.

**A Varnish container is refused on the deployment's own terms.** It would be a second reverse
proxy behind the first, on a 4 GB LXC guest that also serves other sites, doing a job a Caddy
already in the path can do. Nothing about Varnish is wrong; it is the wrong shape for this host.

Souin is also the option API Platform already anticipates: `SouinPurger` ships in the
`api-platform/http-cache` package already sitting in `vendor/`, and sends plain `Surrogate-Key`
headers over HTTP — so the tag-purge path stays open without an ORM-coupled dependency.

**Valkey is not the answer to this question, and the issue's framing of "the dependency is
already paid for" is a trap.** A response cache in Valkey is an *application-level* cache: the
request still reaches PHP, still boots the kernel, still runs the pipeline far enough to
compute a key. That is a real optimisation — it is what Medusa, Saleor and Vendure all chose —
but it is a different mechanism solving a different problem, and choosing it because the
container is already running would be picking the tool by its availability.

Valkey's turn comes for things a shared HTTP cache cannot hold: per-customer-group resolved
values, the activation register (`docs/determinism-and-activation.md` names this explicitly),
and eventually a warm store behind a cache miss. Keep the two questions apart.

**What this costs to run:** no new container, no new port, no new healthcheck, and a cache
bounded in memory on a host where memory is the binding constraint. The cost is a **custom
image build** — Souin is compiled in with `xcaddy`, so the Dockerfile stops building on the
stock `dunglas/frankenphp:1-php8.4` and starts building its own Caddy. That is a real
maintenance obligation, it interacts with `docs/reproducible-image-builds.md` (a module fetched
at build time is one more unpinned remote package unless pinned), and it belongs in the issue
that implements it.

### 5. The cache key is stated in resolver inputs, not only in headers

This is the decision that keeps a shared cache from becoming a data leak, and it is where
`Vary` alone is not enough.

`CLAUDE.md` is emphatic that filtering happens on **resolved** values, never stored ones,
because a resolver's answer can differ per customer group. The same trap applies here in
sharper form. Our catalogue response carries resolved values in the body:

```json
{"code":"1560","price":47000,"currency":"CZK","priceIncludesTax":true,"availability":"in_stock"}
```

`price` came out of `PriceResolver`, and `PriceContext` already names every dimension that can
change it: `currency`, `customerGroup`, `country`, `at`. Cache that body under a key that omits
`customerGroup` and a shared cache will serve the wholesale price to a retail shopper — the
worst failure in the system, because it is invisible and it leaks.

**The rule: every input to a resolver whose output appears in the body is part of the cache
key.** Not "every header a client might send", and not "the request URL" — the *dimensions*.

Two of the four a shared cache would key on for free, by different routes. **Currency is a query
parameter** (`?currency=EUR`, read by `ProductCollectionProvider::requestedCurrency()`), so it
is part of the URL and every shared cache keys on it without being told. **Locale is a header**,
and `Vary: Accept-Language` is what covers it — which is why the existing `vary` list, written
for a cache that never existed, turns out to have been right.

`customerGroup` and `at` are the two still without an answer: neither is a header nor a
parameter today, so an HTTP-level key derived from the request alone would omit them, and the
failure when they arrive is silent. That is the argument for keying on dimensions rather than on
what the client happened to send — and for taking the key from the pipeline, which knows them,
rather than from the request, which does not.

**The key itself is no longer hypothetical — `PipelineCacheKey` is it, and this decision
reduces to using it.** It was written after this document and settles what the paragraphs above
were reaching for: `PipelineCacheKey::forContext()` folds in the locale, the currency, the
viewer and the whole of `Criteria` — limit, cursor, count mode, filters, resolved filters and
sorting — computed at Build, where the criteria are final and nothing has been queried yet.
[implementation/pipeline-cache-key.md](implementation/pipeline-cache-key.md) carries its
rationale under *The pipeline knows who is asking, and the cache key says so*.

So the instruction for whoever ships decision 2 is narrow: **derive the shared cache's key from
`PipelineCacheKey`, and do not assemble a second one from coordinates.** An HTTP key built from
`ProjectionCoordinates` would be exactly the parallel implementation this section set out to
forbid, and it would omit the viewer — the one component that turns a cache into a leak.
`ProjectionCoordinates` keeps its place *inside* the key, where `PipelineCacheKey` already uses
`canonical()` to spell each resolved filter's coordinate, so a key component and the projection
it reads cannot disagree.

**Identity is a dimension here, and Shopware's contrary rule was considered and refused.**
Their `sw-cache-hash` excludes the customer id deliberately — the instructive part of the design,
on the reasoning that being logged in is a boolean while belonging to a group is a dimension.
This core decided otherwise, and `Viewer::cacheKeyPart()` is where: it contributes the *permission
set*, hashed, not merely the identity, because two administrators with different roles may see
different catalogues and keying on the user id alone would serve one the other's response.
Anonymous contributes the literal `anonymous` rather than an absence, so anonymous traffic still
shares one entry — the fragmentation Shopware's rule was protecting against is avoided by the
literal, without buying it with a leak.

**Fragmentation must stay opt-in**, and the constraint outlives the key's implementation.
Shopware's `isCacheHashRequired()` returns false for an anonymous, default-currency request and
deletes the cookie entirely, so the overwhelming majority of traffic shares one entry. Adding a
dimension must not multiply the entries for requests that do not use it — otherwise the first
B2B customer halves the hit rate for everyone else. `PipelineCacheKey` holds that line today by
collapsing anonymous traffic to one literal and bounding the locale to a language-tag shape
before it enters the key; the thing to check when a dimension is added is that a request not
naming it still lands on the same entry it does now.

**`Vary: Authorization` is doing something different from the rest, and should be replaced by
the guest/authenticated split.** `Vary` on a credential means one cache entry per distinct
token, which is not caching — it is a memory leak with a hit rate of zero. Spree's shape is the
right one: decide `public` vs `private, no-store` from whether the request is authenticated at
all, and never let a credentialed response into a shared cache in the first place. `Origin` is
CORS bookkeeping and stays.

### 6. Invalidation: TTL first, tags second, and the tags come from the read path

**Ship TTL-only, then add tags.** These are two deliverables, not one, and conflating them is
how this stalls: `public, s-maxage=300` is correct, useful and small; surrogate keys are the
part that needs an emitter, a purger, a proxy that supports them and a story for what a stale
entry means. A five-minute window is a decision a merchant can be told plainly.

That is also what the survey supports. Spree runs on TTL and content-addressed validators with
no purge path at all. Shopware — the only core with real tags — nevertheless lets its
free-text search results expire on TTL, and purges listings at **category** granularity rather
than tracking which listing a product actually appeared in.

**When tags come, they are emitted by the read path, not by a Doctrine listener.** This is the
answer to the issue's hardest question — how a source that may not be SQL emits tags — and the
survey settles it: Shopware's `CacheTagCollector` depends on a `RequestStack` and an event
dispatcher, nothing more, and the route declares `product-listing-<categoryId>` before it knows
what will answer. Elasticsearch already answers down that exact path in production.

Our version is structurally easier, because `ProductSource::matching()` already returns
identifiers:

```php
readonly class ProductMatches implements \IteratorAggregate, \Countable
{
    public function ids(): array   // product UUIDs, in the requested order
```

**The ids a response was built from are its tags.** They are available whatever answered —
Doctrine today, OpenSearch later — because returning ids rather than entities is already the
contract. Nothing new has to cross the seam, which is the same property that made the
availability filter free (`CLAUDE.md`): the mechanism was already paid for.

**What evicts them is the projection's invalidation listener, which already exists.**
`ProjectionInvalidationListener` collects the variants a flush changed and re-projects them,
gated on the fields that actually matter:

```php
private const array PROJECTED_INPUTS = ['price.amount', 'price.currency', 'available'];
```

A price change is already a re-projection; making it also a tag purge is one more consumer of a
signal the system computes anyway. The one seam to mind is that it collects *variants* while a
tag names a *product* — `ProductVariant` holds its `Product`, so the translation is available
where the signal is, but it is a translation and not an identity. That listener is Doctrine-bound — as Shopware's invalidation
is DBAL-bound — and that is the right place for the coupling: the *write* side knows the
storage, the *read* side must not.

**The known gap, stated rather than discovered later:** a filtered or sorted listing is not
addressed by product id alone, and a product entering or leaving a result set changes a
response whose tags never mentioned it. Shopware hits the same wall and answers with
category-granularity tags plus TTL for the rest. Ours will be the same shape — tags bound the
damage, TTL closes it — and any design promising exactness for arbitrary filter combinations
should be disbelieved.

### 7. Coordinated with the pipeline short-circuit

The issue is right that this and the short-circuit gap must be settled together, and the code
makes the coupling concrete. `ProductCollectionProvider` runs the stages in order, and the
expensive step is the source query between them:

```php
$this->pipeline->run(PipelineStage::Resolve, $pipelineContext);
$this->pipeline->run(PipelineStage::Build, $pipelineContext);
// … error translation elided …
$pipelineContext->setMatches($this->productSource->matching($pipelineContext->criteria));
```

`Pipeline::run()` returns `void`, so no hook can answer instead of the core — the gap
`docs/core-code-study.md` records as "**2. No short-circuit**", whose canonical case is a cache
hit.

**But an HTTP cache in Caddy does not need it.** Caddy answers a hit from its own store
without ever handing the request to the PHP module: no kernel boot, no pipeline, no key
computation, whether it sits in the app container or in front of it. That is the whole reason
to prefer it over an application-level cache, and it is why deciding the HTTP layer does *not*
force the short-circuit decision.

The short-circuit becomes necessary for the *application-level* cache — the Valkey one, for
per-group values a shared cache may not hold. Then a Build-stage hook wants to set a result and
stop, and `run(): void` is in the way. So the ordering is: HTTP caching first, because it is
independent; short-circuit when the application-level cache is designed, with a real hook in
hand rather than in the abstract.

**One thing to fix in passing.** `PipelineContext` carries a determinism latch built for exactly
this purpose — "what lets a response be known cacheable *before* it is computed" — and nothing
reads it. Worse, `OrderedPipeline` marks it **while hooks run**:

```php
if (!$hook->isDeterministic()) {
    $context->markNonDeterministic();
}
$hook->handle($context);
```

That is *observed* cacheability, which `docs/determinism-and-activation.md` explicitly rejects
in favour of declared: "by the time you know the response was cacheable, you have already paid
for computing it." The latch is correct as a safety net and wrong as the mechanism. Since the
activation register and the frozen hook order are both known before the first hook runs, the
union of the active hooks' declarations can be computed up front — and that is what decides
whether this response may carry `public` at all. Not part of this document's scope to build,
but it is the missing link between the two, and its absence is why nothing reads the latch yet.
Nothing outside `OrderedPipeline` does today — which is an argument for building the declared
mechanism, not for deleting the latch: `PipelineContext::isDeterministic()` is the published
safety net that catches a hook the declarations got wrong.

## Summary of the decisions

| Question | Decision |
|---|---|
| Shared cache stores the anonymous catalogue? | **Yes** — `public, max-age=0, s-maxage=300`, plus `stale-while-revalidate` and `stale-if-error` |
| Authenticated responses? | **`private, no-store`**, decided by whether the request is authenticated — not by `Vary: Authorization` |
| `/health`? | **`no-store`**, exempt like it is exempt from version negotiation |
| ETag? | **Off** (implemented), and **none replaces it** — see [etag-and-conditional-requests.md](etag-and-conditional-requests.md): compute dominates transfer, and every cheaper validator needs a column no table has |
| Where does the cache live? | **The app's own Caddy (Souin)** — the host Caddy is v1 and cannot host it; no second proxy, no new container |
| Valkey? | **Not for this.** Application-level caching is a different mechanism for a different problem |
| ESI? | **Out, permanently** — we publish JSON, composition belongs to the storefront |
| Invalidation? | **TTL first, surrogate keys second** — two deliverables, not one |
| Who emits tags? | **The read path**, from `ProductMatches::ids()` — works whatever answered |
| What purges them? | **`ProjectionInvalidationListener`**, which already computes what changed |
| Cache key? | **Derive it from `PipelineCacheKey`** — which already folds in the viewer; never assemble a second one, and never from headers alone |
| Short-circuit? | **Not required for this**, because a shared cache answers before PHP |

## What this does not decide

- **The exact `s-maxage` per endpoint.** 300 s is a starting point chosen for having no purge
  path; a product detail page and a listing may reasonably differ, and the number should move
  once there is traffic to measure rather than three other cores to copy.
- **Whether a cached response may carry a `total`.** `totalIsExact` is `true` today
  (`CLAUDE.md`), and a count served from a cache entry is a number that was exact when computed
  and may not be now. That is a question about what `totalIsExact` promises, and it belongs
  with whoever changes it.
- **Where a declared query parameter reaches its module.** `CLAUDE.md` deliberately leaves this
  open, and the cache key touches it: a parameter that varies the response has to be in the key,
  so the two should be settled against the same real consumer.
- **The activation register's own caching**, which `docs/determinism-and-activation.md` already
  lists as open and which is a Valkey question, not an HTTP one.
- ~~**Whether this API should have an `ETag` at all**, and if so what it is derived from and who
  answers `304`.~~ **Answered** in
  [etag-and-conditional-requests.md](etag-and-conditional-requests.md): none, until the shared
  cache and the tag emitter exist. It also found that responses are sent uncompressed, which is
  a 9× larger saving than a validator and is the transfer work worth doing first.

## What this implies, as separate work

Deliberately not implemented here — the issue produces the argument, and each of these gets its
own issue once the shape is settled:

1. Send `public, s-maxage` on the anonymous catalogue, `private, no-store` when authenticated,
   `no-store` on `/health`. The TTLs are `cache_headers` config; the guest/authenticated split
   is a listener, because `AddHeadersProcessor` cannot branch per request.
2. ~~Turn the ETag **off**.~~ **Done** — `cache_headers.etag: false`. It was hashed from the
   fully rendered body and no conditional request was ever honoured, so it was cost with no
   benefit. **What replaces it is now settled too: nothing**, until 3 and 5 below both exist —
   [etag-and-conditional-requests.md](etag-and-conditional-requests.md) measured compute against
   transfer and found no validator this project can build today pays for itself.
3. Build Caddy with Souin and give it a bounded cache.
4. Compute the cacheability of a response from the *declared* determinism of its active hooks,
   rather than latching it as they run.
5. Emit surrogate keys from `ProductMatches::ids()` and purge them from
   `ProjectionInvalidationListener`.

Order matters: 1 and 2 are small, independent and useful on their own. 3 makes them pay. 4 and 5
are the expensive half and should not block the first three.
