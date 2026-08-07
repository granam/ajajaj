# CLAUDE.md

Guidance for Claude Code working in this repository. Project intent is in [README.md](README.md);
the reasoning behind the decisions below is in [docs/](docs/) and should be read before overturning
any of them.

## Code rules

### Interface first, always

**Anything holding logic is defined as a PHP interface first, then a class implementing it.** That
covers services, connectors, adapters, event listeners, pipeline-stage listeners, data sources,
repositories, and anything a plugin might replace or decorate.

```php
interface ImageStorage
{
    public function store(ImageSource $source, ImagePath $path): StoredImage;
}

final class S3ImageStorage implements ImageStorage { /* … */ }
```

Type-hint the interface everywhere; never the implementation. The reason is specific to this project
rather than general good taste: the whole core is designed to be extended and re-pointed — a data
source swapped from Doctrine to OpenSearch, image storage swapped from local disk to S3, a listener
decorated by a plugin. A concrete class in a constructor signature is a seam that cannot be used.

Value objects, entities, enums, exceptions and DTOs are exempt — they hold state or identity, not
behaviour that anyone would want to substitute.

### Service IDs are snake_case with dots

**Every Symfony service is registered with a `snake_case.dot.notation` ID**, and referenced by that
ID from non-PHP config. Keep the FQCN → dotted `alias:` so type-hint autowiring still works:

```yaml
ajajaj.catalogue.image_storage:
    class: Ajajaj\Catalogue\Image\S3ImageStorage
Ajajaj\Catalogue\Image\ImageStorage:
    alias: ajajaj.catalogue.image_storage
```

Naming: **`ajajaj.<module>.<thing>`**, following the twelve modules in
[docs/modules-and-roadmap.md](docs/modules-and-roadmap.md) — `ajajaj.catalogue.*`,
`ajajaj.pricing.*`, `ajajaj.search.*`.

**Never `app.*`.** That prefix belongs to the shop built *on* this core, not to the core: `App\` is
Symfony's default namespace, so every downstream project will have its own `app.*` services. Sharing
the prefix makes core and shop indistinguishable in `debug:container` and lets a shop silently
override a core service by accidental name collision. Sylius takes the same approach — 2,800+ service
IDs, all prefixed `sylius.`, none `app.`.

Why dotted IDs at all: an IDE class rename silently breaks an FQCN written as a string in YAML, and
this project will reference services from YAML, from listener ordering constraints, and from plugin
manifests.

## Decisions already taken

Do not re-litigate these without reading the document that argues for them. Each was reached from
evidence, and the evidence is cited there.

| Decision | Where |
|---|---|
| Price and stock live on the **variant**, never the product | [docs/core-code-study.md](docs/core-code-study.md) |
| A term is both category and facet; **one canonical result set** | [docs/core-code-study.md](docs/core-code-study.md) |
| Facet value = canonical code **+ separate translatable label** | [docs/core-code-study.md](docs/core-code-study.md) |
| Disjunctive facet counts are a **contract**, not an option | [docs/data-sources.md](docs/data-sources.md) |
| No Doctrine types anywhere in the pipeline, including Build | [docs/data-sources.md](docs/data-sources.md) |
| Listener order is **relative** (`after`/`before`), never numeric priority | [docs/listener-ordering.md](docs/listener-ordering.md) |
| Compile the whole listener graph; gate activation at runtime | [docs/determinism-and-activation.md](docs/determinism-and-activation.md) |
| Pipeline hooks (mutable, P0) ≠ notification events (fire-and-forget, P2) | [docs/pipeline-hooks.md](docs/pipeline-hooks.md) |
| Writes distinguish `absent` ≠ `empty` ≠ `explicit clear` | [docs/priorities.md](docs/priorities.md) |
| Stock is an **append-only ledger**, not a mutable quantity | [docs/priorities.md](docs/priorities.md) |
| API at the root, no `/api` prefix; version via `Accept` header | [README.md](README.md) |
| One `User` holds credentials; `AdminUser` and `Customer` are separate profiles | [docs/auth.md](docs/auth.md) |
| Permissions are **code**, roles are **data**; an endpoint never names a role | [docs/auth.md](docs/auth.md) |
| Scope belongs to the **role assignment**, not the permission | [docs/auth.md](docs/auth.md) |

## Symfony: LTS only

**This project tracks Symfony LTS releases, currently 7.4** — bug fixes to November 2028, security
to November 2029. Do not upgrade to a non-LTS branch, and do not let a Flex recipe or a
`composer require` quietly pull one in: check `extra.symfony.require` after any dependency change.

The reason is the project's own timeline. This core is meant to be maintained for years and
eventually deployed by other people; `what-people-say.md` found that **upgrade burden is what kills
cores**, and that pain concentrates in the framework and extension layers. A branch that loses
support in a year buys features we do not need at a cost we would keep paying. Symfony 8.1 was the
initial install and was moved off deliberately.

### Pinned: symfony/doctrine-bridge < 7.4.14

A workaround for an upstream break, not a preference. **Remove it once `doctrine/dbal` 4.5 is
released.**

From **7.4.14** onward (and throughout 8.x) the bridge's `DoctrineDbalCacheAdapterSchemaListener`
calls `GenerateSchemaEventArgs::setSchema()`, which `doctrine/orm` guards behind
`method_exists(Schema::class, 'edit')` — an API its own source comment labels *"unreleased"*. The
newest published DBAL is 4.4.4 and the guard demands `^4.5`, so **every schema command
(`doctrine:migrations:diff`, `doctrine:schema:update`, `doctrine:schema:validate`) throws before
doing any work.**

Two details that make this hard to diagnose: the listener's own guard is
`method_exists($event, 'setSchema')`, which *passes* — the method exists, it just throws inside. And
it fires even with **zero** DBAL cache adapters registered, so no cache configuration avoids it.
Bisected: 7.4.13 is clean, 7.4.14 is not. Upstream:
[symfony/symfony#64617](https://github.com/symfony/symfony/pull/64617).

## API Platform: providers and DTOs, not entity-as-resource

API Platform 4 handles routing, content negotiation, serialization and OpenAPI. It does **not** drive
the model.

- **Custom state providers and DTOs for everything real** — catalogue reads, anything a shopper or an
  integration sees. Those go through our own seams (`ProductSource`, the pipeline stages), and the
  DTO is the public contract, deliberately separate from the entity.
- **Entity-as-resource only for basic admin CRUD**, where the entity shape genuinely *is* the
  contract and a hand-written DTO would be a copy of it.

API Platform's own design guide agrees: exposing Doctrine entities directly is *"generally
discouraged for large systems or non-CRUD applications where separating public and internal data
models is preferred"*.

**Its routes are mounted under `/_platform`, not `/api`.** This core has no API prefix — the whole
application is the API — so the catalogue lives at the root. The recipe's default also registers its
own `api_entrypoint` at `/`, which collided with ours; we won only because our controller is
registered later, which is luck rather than design. `/_platform` holds what is genuinely API
Platform's: OpenAPI docs, JSON-LD contexts, its error endpoints.

**Formats: the vendor media type maps to the `json` format key**, not a key of its own. A format key
selects an encoder, and a new key without one 500s the moment anything tries to serialize — including
the documentation endpoint. Listing `application/vnd.ajajaj.v1+json` first makes it the default when
a client expresses no preference.

**Documentation is generated, at `/docs`** (`/docs.json` for the raw OpenAPI 3.1). It is derived
entirely from the DTO's constructor types — every property and its nullability, with no annotation
written by hand. That is the clearest payoff of publishing DTOs rather than entities: the schema
describes the public contract because the DTO *is* the public contract.

**Extending the generated docs — two mechanisms, and the choice between them matters:**

- **Per operation, via the `openapi:` argument** on `#[Get]`/`#[GetCollection]`, taking an
  `ApiPlatform\OpenApi\Model\Operation`. Use this for anything a *provider* does that the metadata
  cannot see — query parameters it reads, headers it negotiates, status codes it can raise. Import
  the OpenAPI `Operation`/`Parameter` **aliased**: `ApiPlatform\Metadata` defines classes of the same
  names, and the two mean different things (one configures the endpoint, the other describes it).
- **Globally, by decorating `api_platform.openapi.factory`.** Use this only for paths API Platform
  cannot know about at all — a JWT refresh route, a 2FA check, anything served by a plain controller.

  `ApiPlatform\Metadata` and `ApiPlatform\OpenApi\Model` both define `Operation` and `Parameter`,
  so both must be aliased — see the naming rule below.

Prefer the per-operation form. A global factory that reaches into one endpoint's documentation puts
the description a long way from the code it describes.

**Validate real responses against the published spec**, not just that paths exist.
`ApiMatchesDocumentationTest` fetches `/docs.json` from the running API — never a checked-in copy,
which could be stale — and validates actual responses field by field with
`league/openapi-psr7-validator`.

That is a different test from asserting a path is present, and it catches a different failure: a
weaker check passes while the *schema underneath* is wrong, so a client generated from the spec
breaks and nothing notices. It found exactly that on its first run: `fallback` was published as an
array of strings while the API returns an object.

**Why the generator could not tell** — PHP's `array` is both a list and a hash map, so reflection
alone cannot distinguish `[1,2]` from `['name' => 'cs']`. The `@var array<string, string>` docblock
says which, but Symfony only reads docblocks when **both** `phpstan/phpdoc-parser` *and*
`phpdocumentor/type-resolver` are installed — one without the other silently registers no extractor.
Both are now required dependencies, and the generated schema is correct from the docblock alone.

**Clear the test cache after installing anything that changes schema generation.** The compiled
container caches which extractors exist, so `var/cache/test` built before those two packages were
added kept publishing the old `array` schema — and the contract test failed with the misleading
`expected 'array, null', but 'array' given` long after the code was correct. `rm -rf var/cache/test`,
not just `cache:clear`, which does not always evict a container compiled against a different
dependency set.

No `#[ApiProperty(openapiContext: ...)]` override is needed for this: the generated 3.1 schema is
correct and `league/openapi-psr7-validator` reads it fine. An earlier note here claimed that
validator could not handle `type: ["object","null"]` — that was wrong, and the stale cache was the
whole cause.

Documentation is generated, so it *looks* maintained even when it has stopped matching the code.
That happened three times here: `/docs.json` became unreachable when the formats were narrowed, the
provider's parameters went undocumented, and the `fallback` schema was wrong from the start.

`docs_formats` is a **separate list** from `formats`. Narrowing the resource formats silently made
the documentation unreachable once (`Format "json" is not supported`), so both are named explicitly
and a test asserts `/docs.json` still describes the catalogue.

**Defaults that encode decisions taken elsewhere:** `pagination_partial: true` (no `COUNT(*)` unless
asked — see `docs/core-code-study.md`), and `Accept-Language` in the cache `vary`, without which a
Polish client can be served a Czech-filled cache entry.

## Errors: RFC 9457, one problem plus its `metadata`

Every error is a problem details body. Four standard members, plus **`metadata`** carrying
whatever that problem type publishes:

```json
{
  "type": "https://ajajaj.drdplus.info/errors/unknown-sort-field",
  "title": "Unknown sort field",
  "status": 400,
  "detail": "Cannot sort products by \"price\". Available: code, createdAt.",
  "metadata": { "parameter": "sort", "value": "price", "allowed": ["code", "createdAt"] }
}
```

**`type` is the contract; `detail` is prose.** A client branches on the type URI and never
string-matches the message, which is free to be reworded. Exceptions describe themselves by
implementing `ProvidesApiProblem` — not a central mapping table, which goes stale the first
time someone adds an exception and forgets the entry.

**Domain data goes in `metadata`, never at the top level.** RFC 9457's own examples put
extensions beside `status` (`balance`, `accounts`), and we deliberately do not: a product's
`code` sitting next to an HTTP `status` reads as a response code. Nesting also makes
collision with a standard member impossible by construction. Names inside `metadata` must be
self-describing — `productCode`, never `code`.

**`errors` is reserved, and this is not it.** RFC 9457 defines that extension as *"an array
that describes the details of each validation error"* — several **distinct failures** in one
request. Read endpoints produce exactly one failure each, so publishing it under `errors`
named it wrongly. The write API will genuinely need the array (an import failing on three
fields must report all three); when it lands, `errors` is that member and `metadata` stays
what it is now. Do not repurpose either for the other.

`parameter` follows the SmartBear problems-registry convention. The RFC itself defines only
`pointer`, a JSON Pointer into a request body — wrong for query parameters.

The type base URL is `AJAJAJ_ERROR_TYPE_BASE_URL`, because it differs per deployment. The
`exception` block (class and source line) is debug-only; a 5xx `detail` outside debug is
reduced to a generic line, since an unexpected exception's message can carry a DSN with
credentials. Both are tested — see `tests/Api/`.

## Aliased imports say which one they are

**When two libraries — or two namespaces of one library — export the same class name, alias *both*
with a suffix naming the namespace they came from.** Never alias only one and leave the other bare:
that makes the unqualified name mean "the one I happened to import here", which differs per file.

```php
use ApiPlatform\Metadata\Operation as OperationMetadata;      // configures the endpoint
use ApiPlatform\OpenApi\Model\Operation as OperationModel;    // describes it in the docs
use ApiPlatform\OpenApi\Model\Parameter as ParameterModel;
```

`Operation` alone answers nothing at a glance; `OperationMetadata` and `OperationModel` answer it
without scrolling to the imports. The suffix is the **namespace's own word** — `Metadata`, `Model` —
not an invented label, so it stays obvious where the class actually lives.

The general rule: an alias that names only its library (`OpenApiOperation`) still leaves the *other*
`Operation` unexplained. Name both halves of a collision, or neither is clear.

## Entity identity: UUIDv7 from PostgreSQL, plus `created_at`

Every entity uses the `Ajajaj\Doctrine\IdentifiableEntity` trait — **UUIDv7 primary key generated by
PostgreSQL, and a `created_at` column**. Entities with a genuine natural key (`Locale.code`) keep it
instead; the trait is for everything else.

Three separable decisions, each with a reason worth keeping:

**UUID rather than a sequence**, because an entity imported from another system can keep the identity
it already has. A sequence assigns a new number and demotes the original to a lookup key. This also
matches Clean Architecture's line that the database is a detail while the data model is not — an
autoincrement is a fact about PostgreSQL's sequence generator; a UUID is a fact about the entity.

**v7 rather than v4**, for index locality: v7 is time-ordered, so inserts land at the end of the
B-tree instead of scattering. The known caveat is that v7's ordering is only as good as the
implementation within a single millisecond — measured on PostgreSQL 18, 5,000 generated values came
back with **none out of insertion order**, so its implementation is monotonic rather than the naive
random kind.

**PostgreSQL generates it, not PHP.** UUIDv7 ordering across several application servers is only as
good as their clocks, and we will run more than one FrankenPHP container. One database has one clock.
The accepted cost: `getId()` is null until flush, so an entity is not fully identified in memory.

**`created_at` is a column, never decoded from the id.** Deriving creation time from a primary key
couples every consumer to the key format and breaks silently if the key strategy ever changes. The
timestamp answers "when"; v7's ordering is an optimisation nothing depends on. It is set in the
constructor rather than by a column default, so an entity knows its own creation time before it is
flushed and tests can build one without a database.

**No `options: ['default' => …]` on either column.** Doctrine renders that as a string literal
(`SET DEFAULT 'uuidv7()'`) and propagates it onto every foreign key referencing the column. The
generator supplies the value before the INSERT, so a default would never fire anyway.

## Tests and fixtures

```bash
make ci          # everything, from nothing — what to run before pushing
make test        # phpunit alone
make fixtures    # purge and reload the development catalogue
make migrate     # run migrations
```

**`make ci` starts from zero on purpose**: `clean-cache` deletes `var/cache` and `build` outright,
then the image is rebuilt, the test database is dropped and re-migrated, and only then do the tests
run. A green run therefore means the code is good, not that some cached artefact still happens to
fit it.

It ends with `prod-cache`, which is a **test, not cleanup**. Production is the one environment
nothing else exercises, and a container that only fails to compile there fails during a deploy.
`APP_DEBUG=0` is passed explicitly because the dev compose override sets `APP_DEBUG=1` in the
container — without it the check warms a *debug* prod container, which compiles a different service
set and quietly stops testing what actually deploys.

The same shape as another Symfony project's `ci`, which also brackets the run with a cache wipe
and a prod warmup.

The stack is the usual Symfony one: **PHPUnit + Foundry factories + DAMA
DoctrineTestBundle**, with fixtures loaded through a console command.

**The schema is built once, in `tests/bootstrap.php`, not per test.** DAMA wraps every test in a
transaction and rolls it back, so each test still sees a clean database without paying for a rebuild.
Bootstrap runs **migrations**, not `schema:create` — a migration that only works against a freshly
generated schema is one that fails on deploy, and running them here is what catches that.

Fixtures live in `src/<Module>/DataFixtures/` and load via plain `doctrine:fixtures:load`.

**There is no wrapper command, and there must not be one.** Fixtures purge every table, so the guard
matters — but it belongs at the bundle, not in our code: `DoctrineFixturesBundle` is registered for
`dev` and `test` only in `config/bundles.php`, so the command **does not exist in prod at all**. A
wrapper that checks `APP_ENV` would be strictly weaker (a check that can be edited out) and would
also drag `doctrine.fixtures.loader` into the prod container, where the service is absent — which
breaks container compilation outright.

If a fixture ever needs to be reachable in another environment, change the bundle registration
deliberately rather than routing around it.

Factories (`tests/Factory/`) are for tests; fixtures are for a browsable dev catalogue. The fixture
data is deliberately shaped like the real shop — Czech names, CZK minor units, the shop's numeric
product codes — and **one product is half-translated on purpose**, so the locale-fallback path is
visible just by opening the API.

## Worker mode is not optional context

Production runs FrankenPHP in worker mode: **the kernel boots once and stays resident**. Anything
holding per-request state in a static or a long-lived service leaks into the next request — a
different customer's request. Listeners and services are stateless; state travels in the objects
passed through them.

This is the constraint most easily forgotten and the most expensive to discover in production.

## Working in this repo

```bash
make run     # whole stack, prints URLs
make bash    # shell inside the app container
bin/sf …     # Symfony console in the container (NOT bin/console, which is the in-container entry point)
bin/composer …
```

`reference/` holds eight cloned e-shop cores for study. It is gitignored, **read-only, and never a
dependency** — no code is copied from it and nothing in `src/` may reference it. Licences differ and
several are incompatible with unexamined reuse.

`docs/` is written by a parallel session as well as this one. Prefer adding a new document or a
clearly-marked section over rewriting someone else's analysis.
