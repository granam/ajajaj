# Replaceable data sources

How the pipeline from [pipeline-hooks.md](pipeline-hooks.md) keeps working when the thing answering a
query is Doctrine, OpenSearch, an external PIM, or a cache.

This matters more for us than for most cores. `priorities.md` puts a flat product list in P0 backed
by PostgreSQL, while `core-code-study.md` puts faceted browsing on OpenSearch in P3. **Those are the
same endpoint with a different data source**, roughly two phases apart. If the seam is not designed
now, P3 is a rewrite of everything written against P0. (Since 2026-12-06 facets are to run on
PostgreSQL by default, with OpenSearch optional, see below; the seam is needed all the same.)

## Read: BitBagCommerce/SyliusElasticsearchPlugin

Cloned to `reference/bitbag-elasticsearch` (Feb 2026, Sylius ^2.0, FOSElasticaBundle ^6.0). This is
the plugin behind the "best plugin experience" above, so its actual mechanism is worth reading rather
than inferring.

**It takes the route.** `config/routing.yml` re-declares Sylius's own taxon path and points it at its
own controller:

```yaml
bitbag_sylius_elasticsearch_plugin_shop_taxon_products:
    path: /{_locale}/taxons/{slug}
    defaults:
        _controller: bitbag_sylius_elasticsearch_plugin.controller.action.shop.taxon_products_search
```

It also ships its own `Controller/`, `Repository/`, `Finder/` and `QueryBuilder/`. Its repositories
implement **its own interfaces**, not Sylius's — because, as shown below, Sylius's cannot be
implemented by anything that is not Doctrine.

**Its seam is `ShopProductsFinderInterface`:**

```php
interface ShopProductsFinderInterface
{
    public function find(array $data): Pagerfanta;
}
```

Two things to take from that signature, one good and one not.

**Good: `array $data` in.** The input is a plain array assembled by `RequestDataHandler` classes —
`TaxonDataHandler`, `PaginationDataHandler`, `ShopProductsSortDataHandler`. That is our **Resolve**
stage under a different name, and it is storage-agnostic: nothing about Elasticsearch appears in it.

**Not good: `Pagerfanta` out**, and the implementation builds `Elastica\Query\BoolQuery` directly. So
the return type is a pagination library and the internals name Elastica. The seam is narrower than
Sylius's, but it is still shaped around one engine — swapping Elasticsearch for OpenSearch here means
editing the finder, not implementing an interface.

**The part worth stealing outright is the facet registry:**

```php
interface FacetInterface
{
    public function getAggregation(): AbstractAggregation;
    public function getQuery(array $selectedBuckets): AbstractQuery;
    public function getBucketLabel(array $bucket): string;
    public function getLabel(): string;
}
```

with `AttributeFacet`, `OptionFacet`, `PriceFacet`, `TaxonFacet` implementations and an
`AutoDiscoverRegistry`. **A facet is one object that knows both how to aggregate itself and how to
filter by itself** — which is exactly the pairing our design needs, since a facet's aggregation must
exclude its own filter (`core-code-study.md`). Adding a facet is adding a class, not editing core.

The lesson overall: **the plugin is good because it re-implemented the whole read path, not because
Sylius let it substitute one.** That is a fine outcome for a plugin and a bad one for a core — it is
precisely the work we are trying to make unnecessary. And note what it could not avoid inheriting:
`find(array $data)` is untyped, so the contract between Resolve and the finder is documentation
rather than a type.

## Why the Sylius seam forced that, and why ours must not

The best plugin experience on this project so far is a Sylius Elasticsearch plugin taking over the
job core Doctrine repositories were doing. That is worth taking seriously — and worth understanding
precisely, because the reason it *worked* is also the reason it had to be so invasive.

Sylius's `ProductRepositoryInterface` declares:

```php
use Doctrine\ORM\QueryBuilder;

public function createListQueryBuilder(string $locale, mixed $taxonId = null): QueryBuilder;
public function createShopListQueryBuilder(...): QueryBuilder;
```

**The abstraction leaks at the top.** The interface imports Doctrine and every implementation must
return a Doctrine object, so the interface can only ever be backed by Doctrine. An Elasticsearch
implementation cannot satisfy it — not because Elasticsearch is unsuitable, but because the contract
names a class from the ORM.

So the plugin could not *implement* the seam; it had to **replace the layer above it** — its own
controllers, its own listing path, its own resource loading. That is why it feels like a real
substitute for the core's query job, and it is also why substituting it is a large piece of work
rather than a service alias.

**The lesson is not "avoid Doctrine".** It is that the type in the interface decides what can ever
implement it.

Contrast Shopware, whose equivalent is:

```php
interface EntitySearcherInterface
{
    public function search(EntityDefinition $definition, Criteria $criteria, Context $context): IdSearchResult;
}
```

No Doctrine, no DQL, no query builder — **criteria in, IDs out**. That is exactly why its OpenSearch
searcher can *decorate* the SQL one and callers never branch, while the Sylius plugin had to go
around.

## The seam

One interface, deliberately narrow:

```php
interface ProductSource
{
    public function search(Criteria $criteria): ResultSet;   // ids + total + facet counts
}
```

- **`Criteria`** — the typed object from the Build stage. Filters, sorting, pagination, requested
  aggregations. It names **fields, not columns**, and contains no SQL, DQL or OpenSearch DSL.
- **`ResultSet`** — identifiers, a total (subject to `?countMode=`), and facet counts. **Not entities.**

Implementations: `DoctrineProductSource`, `OpenSearchProductSource`, later a `CachedProductSource`
decorating either, or a `PimProductSource` for a catalogue we do not own.

### Why the result is IDs, not entities

Taken from Shopware, which disables `_source` on its index and returns only IDs, then hydrates from
the database. The property that buys: **a stale index can produce a wrong ordering or a wrong count,
but it can never display a stale price.** Presentation always comes from the authoritative store.

It also keeps the seam narrow. If a source returned entities, every source would need to know about
hydration, translations, media and price resolution — and each would get it subtly differently.

> **Correction (source-verified, 2026-08): IDs alone do not buy that property, and Shopware does not
> have it.** A later pass read the Shopware source directly and refuted two halves of the paragraph
> above. `_source` is **not** disabled — `ProductListingLoader::addExtensions()` attaches the whole
> indexed document to the entity as the `search` extension. And the id-then-rehydrate pipeline is
> real (`resolveIds()` → `searchIds()`, then `resolveData()` re-reads through the DAL, whose only
> `EntityReaderInterface` implementation is the DBAL one) yet still renders a stale price:
> `PriceListingFilterHandler` registers a `StatsAggregation` over `product.cheapestPrice`, which
> with Elasticsearch active is hydrated as raw index numbers and rendered directly as the
> price-filter slider bounds.
>
> **The rule that survives is narrower and sharper: an aggregation over a resolved field is a
> displayed value too.** Returning IDs prevents a stale *row* being shown; it does nothing about a
> stale *number* computed inside the engine. So the guarantee has to be stated about what the
> storefront renders, not about what `matching()` returns — nothing derived from the index may
> become a number a client sees.
>
> Medusa is the design that holds: its index query forces ids-only down into the generated SQL, then
> re-runs the live query with the pricing context attached. Nothing else was found in six cores that
> keeps the property under aggregation.

## Where each stage sits

Mapping onto the four stages, this is what the seam changes:

| Stage | Data-source-aware? | Notes |
|---|---|---|
| **Resolve** | No | Speaks the API's vocabulary (`?brand=acme`). Unchanged whichever source answers |
| **Build** | **The boundary** | Listeners mutate `Criteria` — still storage-agnostic. The *source* translates it |
| **Fetch** | Calls the source | Receives a `ResultSet` of IDs; hydration is a separate, source-independent step |
| **Render** | No | Shapes the payload. Cannot tell where the data came from |

**Three of four stages never learn which source answered.** A listener written in P0 against
PostgreSQL keeps working against OpenSearch wherever a deployment configures it, provided it only
touched `Criteria` and the result — which the "no Doctrine outside Build" rule already requires.

The translation from `Criteria` to DQL or to OpenSearch DSL lives **inside** each source, and is the
only code that knows both.

## The hard part: not every source can do everything

This is where the abstraction gets dangerous, and where a comfortable design would lie.

OpenSearch can compute facet counts in one round trip. PostgreSQL can do it, expensively. A remote
PIM probably cannot do it at all. Full-text relevance ranking is native to one and awkward in the
others.

Two honest options, and a dishonest one:

- **Dishonest:** define the interface as the *union* of everything, and have sources silently ignore
  what they cannot do. This produces a listing that quietly returns unranked results, or facet counts
  that are wrong rather than absent. It is the failure mode `core-code-study.md` found in Shopware's
  silent SQL fallback.
- **Capability declaration.** A source states what it supports; asking for an unsupported capability
  is an error, not a degradation. Verbose, and honest.
- **Narrow the interface to the intersection** — only what every source can do — and put facet counts
  behind a *separate* interface that only some sources implement.

**Take the third, with the second as the escape hatch.** `ProductSource` covers filtering, sorting
and pagination — the things any store can do. `FacetedSource` is a separate interface for aggregation
counts. A caller needing facets asks for `FacetedSource` and fails loudly at wiring time if the
configured source does not provide it, rather than at request time with wrong numbers.

Within `FacetedSource`, take the BitBag plugin's registry shape: **a facet is one object that knows
both how to aggregate itself and how to filter by itself.** Keeping those two together in one class
is what makes "exclude a facet's own filter from its own aggregation" expressible at all — the two
halves have to agree, and splitting them across a config file and a query builder is how they drift.
Adding a facet should be adding a class.

**`FacetedSource` must guarantee disjunctive counts, not merely permit them.** The storefront audit in
[what-people-say.md](what-people-say.md) found that of nine cores, **only Spree gets this right**.
Shopware has the logic but gates it behind a request flag the listing render never sets. Vendure's
count query shares a WHERE clause with its result query, so unselected values *disappear* — making
multi-select unreachable in practice despite the API appearing to support it. Saleor and Medusa have
no facet-count API at all.

The lesson is about interface design, not about those projects: **a correctness property that an
implementation may opt out of will be opted out of.** So excluding a facet's own selections belongs
in the `FacetedSource` contract and in the conformance suite, not in each implementation's judgement.
An implementation that cannot do it should fail to satisfy the interface rather than satisfy it
badly.

One correction to their shape: their `FacetInterface` returns `Elastica\Aggregation\AbstractAggregation`
and `Elastica\Query\AbstractQuery` — engine types in the interface, the same leak as Sylius's
`QueryBuilder`, one layer down. Ours should return storage-agnostic descriptions that each source
translates, or the facet registry is welded to OpenSearch exactly as theirs is to Elastica.

That also lines up with the decision already taken: **faceted browsing on OpenSearch fails with 503
rather than falling back**, because a SQL fallback computing live facet counts is the query that
takes the database down.

## Settled 2026-12-06: PostgreSQL counts facets, OpenSearch is optional

**Every deployment is to be able to run faceted browsing on PostgreSQL alone.** The default
`FacetedSource` will be a Doctrine implementation running on PostgreSQL, and OpenSearch a second
one, which a shop configures when its catalogue or traffic needs it. A small shop should not have to
run a search cluster to show a checkbox with a count next to it. So the OpenSearch facet engine is
planned as performance work, in P4 of [priorities.md](priorities.md), not as part of the facets
feature. A feature supported only with OpenSearch (below) takes the OpenSearch service into its own
tier.

- **One contract, two implementations.** Both must pass one conformance suite: the same criteria,
  the same expected identifiers, the same disjunctive counts, approximate on neither engine. Where
  the engines are known to differ, name collation and OpenSearch's approximate `terms` counts above
  the shard size, the suite settles it, not each implementation's judgement.
- **The default stays inside the port promise.** Its counts are portable SQL through Doctrine, like
  `DoctrineProductSource`, so a port of [database-engine.md](database-engine.md) inherits it. Should
  a count need engine-specific SQL, the same change adds `FacetedSource` to that document's list of
  what a port supplies, and corrects its audit of raw-SQL sites and the matching rule in
  `CLAUDE.md`.
- **Counting on PostgreSQL has to be made safe, not assumed safe.** The earlier passes objected to
  the query itself as well as to its timing. So the default counts from indexed real columns or the
  projection, one grouped query per facet, never from attribute rows joined once per selected filter
  (the EAV shape `core-code-study.md` rejects). The anonymous catalogue is to become
  shared-cacheable ([http-caching.md](http-caching.md)), but every filter combination is its own
  cache entry there, so caching spares repeat views, not the count queries in general.
- **The engine is chosen in configuration, never at runtime.** A deployment configured with
  OpenSearch whose OpenSearch is down still answers 503 with `Retry-After`
  ([priorities.md](priorities.md)), and never falls back to PostgreSQL: the heavy count query would
  land on a database never prepared for it, exactly when search is already broken.
- **A feature PostgreSQL cannot serve is "supported only with OpenSearch", and says so.** Where SQL
  cannot do it at all, or only too slowly to be usable, the feature is published as OpenSearch-only
  rather than built badly on SQL or held back from everyone. Such a feature:
  - is a capability interface of its own, which only the OpenSearch source implements (the third
    option above, applied per feature);
  - exists exactly where the deployment's configured engine provides it, with no switch of its own:
    there it declares its query parameters, and elsewhere they are neither published nor accepted
    (an unknown parameter is refused already, with the accepted list in `expected.allowed`);
  - makes anything that requires it, such as a hook asking for the capability, fail the container
    build on a deployment whose engine lacks it, as the registry passes fail, never a request;
  - is listed below with its reason, either "impossible in SQL" or "too slow" with the measurement
    that showed it. Everything not listed must pass the conformance suite on both engines.

Declaring parameters per engine needs **machinery the registry does not have yet**:
`QueryParameterRegistryPass` collects every tagged `DeclaresQueryParameters` on every deployment.
The first OpenSearch-only feature adds it: its declaration has to stay out of what
`config/services.yaml` loads and tags on every deployment (the `src/` resource scan and the
`_instanceof` tag), and be registered by the configuration that selects the engine.

**Supported only with OpenSearch, so far:** nothing. Relevance-ranked full-text search is the first
candidate (see *Not decided*).

This replaces the choice of engine that `priorities.md` stated in a heading reading "Facet counts
are OpenSearch-only", and `core-code-study.md`'s "facets belong in the index". The no-fallback half
of the first stands.

## Consequences worth accepting deliberately

**Some queries will be worse than hand-written ones.** A generic `Criteria`-to-DQL translator will
never produce the query a specialist would write for one hard page. The escape hatch is a
purpose-built source implementation for that endpoint — *not* leaking a query builder through the
seam for one caller, which reopens the hole this whole design closes.

**That escape hatch must be a documented, first-class path**, not something reached for in shame.
`what-people-say.md` found the same wall in five independent cores: a 500k-SKU import through
Shopware's DAL took 33 hours and under 3 hours rewritten against DBAL directly, and Shopware's own
documentation concedes the flexibility costs performance. Every core with a universal data
abstraction has a scale at which people bypass it. Ours will too — the difference is whether
bypassing is a supported route or a hack that rots.

**`Criteria` becomes a public contract.** Every plugin touching Build depends on its shape, so
changing it is a breaking change. Keep it small and add deliberately, exactly as with the dependency
dimensions in [determinism-and-activation.md](determinism-and-activation.md).

**Two sources will disagree.** PostgreSQL sorting by name and OpenSearch sorting by name will differ
on collation the first time a Czech `ř` appears. Worth a shared conformance test suite run against
every source — the same criteria, the same expected IDs — rather than discovering it from a customer.

## Not decided

- **Does `Criteria` express relevance/ranking at all?** It is native to OpenSearch and nearly absent
  from SQL. Including it makes the SQL source a second-class implementation; excluding it means
  full-text search bypasses the seam. A third answer now exists: a separate capability, supported
  only with OpenSearch, which leaves the SQL source whole for everything else.
- **Where hydration lives.** IDs come back; something turns them into API payloads. Probably a
  Fetch-stage service independent of the source, but it interacts with the translation and price
  resolution questions from `core-code-study.md`.
- **Whether writes get the same treatment.** P0 is read-heavy. A write pipeline probably wants
  validate/persist/react rather than resolve/build/fetch/render, and a write source may not be
  replaceable at all — the database stays authoritative.
