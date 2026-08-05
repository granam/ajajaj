# Replaceable data sources

How the pipeline from [pipeline-hooks.md](pipeline-hooks.md) keeps working when the thing answering a
query is Doctrine, OpenSearch, an external PIM, or a cache.

This matters more for us than for most cores. `priorities.md` puts a flat product list in P0 backed
by PostgreSQL, while `core-code-study.md` puts faceted browsing on OpenSearch in P3. **Those are the
same endpoint with a different data source**, roughly two phases apart. If the seam is not designed
now, P3 is a rewrite of everything written against P0.

## What the Sylius Elastic plugin got right, and why it had to be a replacement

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
- **`ResultSet`** — identifiers, a total (subject to `?count=`), and facet counts. **Not entities.**

Implementations: `DoctrineProductSource`, `OpenSearchProductSource`, later a `CachedProductSource`
decorating either, or a `PimProductSource` for a catalogue we do not own.

### Why the result is IDs, not entities

Taken from Shopware, which disables `_source` on its index and returns only IDs, then hydrates from
the database. The property that buys: **a stale index can produce a wrong ordering or a wrong count,
but it can never display a stale price.** Presentation always comes from the authoritative store.

It also keeps the seam narrow. If a source returned entities, every source would need to know about
hydration, translations, media and price resolution — and each would get it subtly differently.

## Where each stage sits

Mapping onto the four stages, this is what the seam changes:

| Stage | Data-source-aware? | Notes |
|---|---|---|
| **Resolve** | No | Speaks the API's vocabulary (`?brand=acme`). Unchanged whichever source answers |
| **Build** | **The boundary** | Listeners mutate `Criteria` — still storage-agnostic. The *source* translates it |
| **Fetch** | Calls the source | Receives a `ResultSet` of IDs; hydration is a separate, source-independent step |
| **Render** | No | Shapes the payload. Cannot tell where the data came from |

**Three of four stages never learn which source answered.** A listener written in P0 against
PostgreSQL keeps working in P3 against OpenSearch, provided it only touched `Criteria` and the
result — which the "no Doctrine outside Build" rule already requires.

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

That also lines up with the decision already taken: **faceted browsing fails with 503 rather than
falling back**, because a SQL fallback computing live facet counts is the query that takes the
database down.

## Consequences worth accepting deliberately

**Some queries will be worse than hand-written ones.** A generic `Criteria`-to-DQL translator will
never produce the query a specialist would write for one hard page. The escape hatch is a
purpose-built source implementation for that endpoint — *not* leaking a query builder through the
seam for one caller, which reopens the hole this whole design closes.

**`Criteria` becomes a public contract.** Every plugin touching Build depends on its shape, so
changing it is a breaking change. Keep it small and add deliberately, exactly as with the dependency
dimensions in [determinism-and-activation.md](determinism-and-activation.md).

**Two sources will disagree.** PostgreSQL sorting by name and OpenSearch sorting by name will differ
on collation the first time a Czech `ř` appears. Worth a shared conformance test suite run against
every source — the same criteria, the same expected IDs — rather than discovering it from a customer.

## Not decided

- **Does `Criteria` express relevance/ranking at all?** It is native to OpenSearch and nearly absent
  from SQL. Including it makes the SQL source a second-class implementation; excluding it means
  full-text search bypasses the seam.
- **Where hydration lives.** IDs come back; something turns them into API payloads. Probably a
  Fetch-stage service independent of the source, but it interacts with the translation and price
  resolution questions from `core-code-study.md`.
- **Whether writes get the same treatment.** P0 is read-heavy. A write pipeline probably wants
  validate/persist/react rather than resolve/build/fetch/render, and a write source may not be
  replaceable at all — the database stays authoritative.
