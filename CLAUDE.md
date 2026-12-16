# CLAUDE.md

Guidance for Claude Code working in this repository. Project intent is in [README.md](README.md);
the reasoning behind the decisions below is in [docs/](docs/) and should be read before overturning
any of them.

**This file holds the rules. [docs/implementation/](docs/implementation/) holds why they exist and
what bites.** A section that names a file there is only the short form. **Read that file before you
change the code the section covers:** the short form does not list every trap, and several of the
failures behind these rules are silent.

**Keep this file small.** A new rule goes here in a few lines, and its reasoning goes in the linked
file.

## Code rules

### Interface first, always

**Anything a caller reaches by type is a PHP interface first, then a class implementing it:**
services, connectors, adapters, data sources, repositories, and anything a plugin might replace or
decorate.

```php
interface ImageStorage
{
    public function store(ImageSource $source, ImagePath $path): StoredImage;
}

class S3ImageStorage implements ImageStorage { /* … */ }
```

Type-hint the interface everywhere, never the implementation. The core is built to be re-pointed,
and a concrete class in a constructor signature is a seam nobody can use.

Exempt: value objects, entities, enums, exceptions, DTOs, kernel and Doctrine event listeners, and
decorators. Pipeline hooks **do** keep their interface: `PipelineHook` is what `_instanceof` tags
and what the ordering graph names.

### Service IDs are snake_case with dots

- **Every Symfony service has a `snake_case.dot.notation` ID, named `ajajaj.<module>.<thing>`**
  (data fixtures excepted). How `<module>` and `<thing>` follow from the class is in
  [naming.md](docs/implementation/naming.md). Non-PHP config references that ID. **Never `app.*`:**
  it belongs to the shop built *on* this core.
- Why dotted: services are referred to from outside PHP, and an IDE class rename silently breaks an
  FQCN written as a string in YAML.
- Add an FQCN `alias:` for **how a caller would name the service**: on the interface when it is a
  seam (`ProductSource`, `PriceResolver`); on its own class when it is not substituted by type
  (listeners, API Platform providers and processors, declaration classes whose interface is only a
  tag marker); **no alias** when nothing should autowire it (the idempotency `\Redis`, the
  problem-schema decorator).

```yaml
ajajaj.catalogue.image_storage:
    class: Ajajaj\Catalogue\Image\S3ImageStorage
Ajajaj\Catalogue\Image\ImageStorage:
    alias: ajajaj.catalogue.image_storage
```

Full text: [services-and-interfaces.md](docs/implementation/services-and-interfaces.md)

### Names follow one rulebook

**Read [naming.md](docs/implementation/naming.md) before naming anything.**
`tests/CodingRules/NamingConventionsTest.php` checks the rules it marks ✔. The ones most easily
broken:

- One concept, one word: `allowed` (not `supported`), admin, `countMode`, registry.
- A problem's published `type` and `title` are written in its module's map, never derived from a
  class name. A new one starts as its exception's name.
- An implementation is *how* + *interface* (`DoctrineProductSource`).
- An exception is in an `Exceptions/` folder beside the code that throws it; thrown from several
  folders, it moves up to the closest one holding them all. No `Exception` suffix, and the name
  reads as what happened: `SortFieldUnknown`, `ProductNotFound`, `ProductLacksVariant`.
- Tags are `ajajaj.<module>.<thing>`, like service IDs, and singular.
- A boolean column is `is_<state>`; an index we name is `idx_<table>_…` or `uniq_<table>_…`.

## Decisions already taken

Do not re-litigate these without reading the document that argues for them. Each was reached from
evidence, and the evidence is cited there.

| Decision | Where |
|---|---|
| Price and stock live on the **variant**, never the product | [docs/core-code-study.md](docs/core-code-study.md) |
| A term is both category and facet; **one canonical result set** | [docs/core-code-study.md](docs/core-code-study.md) |
| Facet value = canonical code **+ separate translatable label** | [docs/core-code-study.md](docs/core-code-study.md) |
| Disjunctive facet counts are a **contract**, not an option | [docs/data-sources.md](docs/data-sources.md) |
| Facets run on **PostgreSQL by default**; OpenSearch is optional, never a runtime fallback; a feature SQL cannot serve is **OpenSearch-only by declaration** | [docs/data-sources.md](docs/data-sources.md) |
| No Doctrine types anywhere in the pipeline, including Build | [docs/data-sources.md](docs/data-sources.md) |
| Listener and decorator order is relative (`after`/`before`), never numeric priority; a vendor listener is named by an **anchor** | [docs/listener-ordering.md](docs/listener-ordering.md) |
| Compile the whole listener graph; gate activation at runtime | [docs/determinism-and-activation.md](docs/determinism-and-activation.md) |
| Pipeline hooks (mutable, P0) ≠ notification events (fire-and-forget, P2) | [docs/pipeline-hooks.md](docs/pipeline-hooks.md) |
| A Render hook reshapes each resource; it may never change the page's **membership** — enforced in dev/test, opt-in in prod | [docs/pipeline-hooks.md](docs/pipeline-hooks.md) |
| Writes distinguish `absent` ≠ `empty` ≠ `explicit clear` | [docs/priorities.md](docs/priorities.md) |
| PATCH is JSON Merge Patch; PUT is full replacement, **off unless a deployment offers it**; no DELETE | [docs/write-api.md](docs/write-api.md) |
| `Idempotency-Key` is honoured: replay a finished repeat, `423` an in-flight one, `409` a reused key | [docs/write-api.md](docs/write-api.md) |
| The idempotency store is a **seam**; Valkey is the default, not the contract | [docs/write-api.md](docs/write-api.md) |
| The rate limit counts in the **database by default**, in Valkey when a deployment opts in; on the injected clock; it fails open | [rate-limit.md](docs/implementation/rate-limit.md) |
| A request body's failures are 422s addressed by JSON Pointer | [docs/write-api.md](docs/write-api.md) |
| A problem's published type is written in its module's map, **never derived from a class name** | [errors.md](docs/implementation/errors.md) |
| Stock is an **append-only ledger**, not a mutable quantity | [docs/priorities.md](docs/priorities.md) |
| P0 stock answers availability only; quantity is a later interface | [stock.md](docs/implementation/stock.md) |
| An availability filter names states, unions them, and defaults to none | [stock.md](docs/implementation/stock.md) |
| Sources filter on **resolved** values, never on stored columns | [filtering.md](docs/implementation/filtering.md) |
| Resolved values reach the filter engine through a **projector**, never a connector | [docs/projection.md](docs/projection.md) |
| A validity window is **evaluated at read time**, never projected away | [docs/projection.md](docs/projection.md) |
| A batch resolver answers **every subject**; only a *coordinate* may be absent | [docs/projection.md](docs/projection.md) |
| Query parameters are **declared by their module**; the accepted set is the union | [query-parameters.md](docs/implementation/query-parameters.md) |
| Every instant comes from the clock; SQL gets it as a bound parameter | [clock.md](docs/implementation/clock.md) |
| API at the root, no `/api` prefix; version via `Accept` header | [README.md](README.md) |
| `/` shows a browser the API docs; the spec is `/openapi.json`, named for what it serves | [api-platform.md](docs/implementation/api-platform.md) |
| Version is negotiated on every route; format only where API Platform does not | [content-negotiation.md](docs/implementation/content-negotiation.md) |
| An endpoint's versions are the **intersection** of what each participant declares it can produce | [content-negotiation.md](docs/implementation/content-negotiation.md) |
| Migrations are Nextras SQL; a diff obeys `migrations/ignored.sql` | [migrations.md](docs/implementation/migrations.md) |
| A *structural* migration renders per platform; a *data* migration stays engine-bound | [docs/platform-rendered-migrations.md](docs/platform-rendered-migrations.md) |
| The migration runner is a **seam**; nextras is the default, not the contract | [docs/database-engine.md](docs/database-engine.md) |
| Code sequences are **declared and migrated**, never filtered or ignored | [migrations.md](docs/implementation/migrations.md) |
| One `User` holds credentials; `AdminUser` and `Customer` are separate profiles | [docs/auth.md](docs/auth.md) |
| Permissions are **code**, roles are **data**; an endpoint never names a role | [docs/auth.md](docs/auth.md) |
| Scope belongs to the **role assignment**, not the permission | [docs/auth.md](docs/auth.md) |
| The permission vocabulary is **generated, declared per module, and closed** | [permissions.md](docs/implementation/permissions.md) |
| Catalogue reads are public; writes name a permission, never a role | [authorization.md](docs/implementation/authorization.md) |
| The pipeline carries the **viewer**, and a cache key folds it in | [pipeline-cache-key.md](docs/implementation/pipeline-cache-key.md) |
| The first admin is a console command; the `super-admin` role is a migration | [authorization.md](docs/implementation/authorization.md) |
| A short JWT names the user and nothing more; a rotated refresh token renews it | [authorization.md](docs/implementation/authorization.md) |
| Negotiation answers before authorization; the firewall sits between them | [authorization.md](docs/implementation/authorization.md) |
| A build resolves no unpinned remote package; a pin alone is not enough | [docs/reproducible-image-builds.md](docs/reproducible-image-builds.md) |
| PostgreSQL is the committed engine; every place it binds is a seam (being overturned by [#140](https://github.com/granam/ajajaj/issues/140): MySQL/MariaDB too; holds until that lands) | [docs/database-engine.md](docs/database-engine.md) |
| Seams are verified on MariaDB only, out of tree, and never on the PR check (being overturned by [#140](https://github.com/granam/ajajaj/issues/140): both engines on every PR) | [docs/engine-seam-verification.md](docs/engine-seam-verification.md) |
| The Docker stack is the main target; **cheap shared hosting is a supported floor**: PHP and MySQL/MariaDB, FTP upload, migrations by webhook (target of [#140](https://github.com/granam/ajajaj/issues/140); not built yet) | [docs/cheap-hosting.md](docs/cheap-hosting.md) |
| Published docs are versioned per major, on the code branch | [docs/public-documentation.md](docs/public-documentation.md) |
| Doc snippets are **extracted** from tested fixtures, never executed as markdown | [docs/public-documentation.md](docs/public-documentation.md) |
| A shop serves its **HTML manual at `/manual`**, per request, in dev or when enabled; a JSON request there is the API's | [docs/public-documentation.md](docs/public-documentation.md) |
| External links are checked **weekly**, never on a pull request | [documentation.md](docs/implementation/documentation.md) |
| The anonymous catalogue is **shared-cacheable**; the key is resolver dimensions | [docs/http-caching.md](docs/http-caching.md) |
| No `ETag` until a shared cache can revalidate one; compress before validating | [docs/etag-and-conditional-requests.md](docs/etag-and-conditional-requests.md) |

## Symfony: LTS only

**This project tracks Symfony LTS releases, currently 7.4.** Do not move to a non-LTS branch, and do
not let a Flex recipe or `composer require` pull one in: check `extra.symfony.require` after any
dependency change. Full text: [symfony-lts.md](docs/implementation/symfony-lts.md)

## Migrations: Nextras, and an `ignored.sql` for what a diff must not touch

- **Timestamped SQL files run by `nextras/migrations`, not Doctrine Migrations.**
  `migrations/structures/` is schema, `basic-data/` is data every environment needs, `dummy-data/`
  is unused.
- Everything that migrates goes through `Ajajaj\Migrations\MigrationRunner`
  (`ajajaj.migrations.runner`). The commands are `ajajaj:migrations:continue`, `:reset` and
  `:create`.
- `make migrate` applies what is pending. `make create-migration` writes a migration, which you then
  rename. `make ci` runs both guards: `make check-missing-migrations` (an entity change with no
  migration) and `make check-empty-migrations` (a committed migration that runs no SQL; comments
  alone count as empty).
- An index or other schema that SQL adds but the mapping does not declare is proposed for dropping
  by the next diff. Declare it on the entity too.
- `migrations/ignored.sql` is currently empty. It takes bare statements only: **a comment line makes
  the entry silently ignore nothing.** The runner's own table and sequence are hidden by
  `doctrine.dbal.schema_filter` instead.
- A `basic-data` migration must be timestamped **after** the structures it depends on: Nextras
  orders by filename across all groups.

### Code sequences are declared, so the schema tooling can be believed

A module declares its sequences (`DeclaresCodeSequences`) **and a migration builds them**, so a new
prefix needs a migration. `CodeSequenceSchemaListener` adds them to the schema Doctrine expects.
Describe them; do not filter or ignore them. The runtime `CREATE SEQUENCE IF NOT EXISTS` in
`SequenceCodeGenerator` stays.

Full text: [migrations.md](docs/implementation/migrations.md)

## PostgreSQL is committed, and every place it binds is a seam

- PostgreSQL is the engine this core targets, not re-litigated per deployment. The PR check never
  runs another engine; the seams are verified on MariaDB separately
  ([docs/engine-seam-verification.md](docs/engine-seam-verification.md)). What is promised is that a
  port is tractable, not that it works.
- A port supplies its own migration set, an `EntityIdGenerator` and a `CodeGenerator`.
  **Engine-specific SQL in `src/` belongs only in those two generators.**
- A port or a shop re-points service ids in `config/overrides/`, which loads last.
- The core also assumes a `uuid` column takes an id's string form, and a case-sensitive collation
  ([docs/mariadb-port-run.md](docs/mariadb-port-run.md)). **An id or entity bound into a query
  without the `uuid` type** (as a string, or untyped) silently matches nothing on a binary column.
- `AJAJAJ_MIGRATIONS_DIR` moves the migration set. `nextras_migrations.driver` must stay a literal
  (an env placeholder fails container compilation). Change the two together.
- `IdentifiableEntity` names a **service id**, not a class, in `#[ORM\CustomIdGenerator]`. Drifting
  back to a class name fails silently: every substitution is ignored.

Full text: [postgresql.md](docs/implementation/postgresql.md), and
[docs/database-engine.md](docs/database-engine.md)

## API Platform: providers and DTOs, not entity-as-resource

- API Platform does routing, content negotiation, serialization and OpenAPI. It does **not** drive
  the model. **Everything real uses custom state providers and DTOs**; entity-as-resource is only
  for basic admin CRUD where the entity shape genuinely is the contract.
- There is **no `/api` prefix**, and none for API Platform's own routes either: `/openapi`,
  `/errors`, `/validation_errors` and `/.well-known` are at the root, so watch for a resource that
  wants one of those names. The guides are to be the manual, at `/manual`.
- **`/` shows a browser the API documentation** (Swagger UI; a client ranking `text/html` above
  JSON) and gives everyone else the JSON entrypoint. The route says it also serves `text/html`
  with `AlsoServedMediaTypes::DEFAULT`, so HTML waives a version there as on any route serving
  it. The spec is `/openapi.json`: `api_doc` is redefined **by name**, because Swagger UI links
  through the name. Twig is installed for that page alone.
- The vendor media type maps to the `json` format key (a new key with no encoder fails the metadata
  build) and is listed first. `docs_formats` is a separate list from `formats`.
- Docs are generated at `/openapi` (`/openapi.json`) from DTO constructor types. An `array` member needs a
  `@var` docblock to say list or map; both `phpstan/phpdoc-parser` and `phpdocumentor/type-resolver`
  must stay installed. After installing anything that changes schema generation, run
  `make clean-cache`: it also removes `build/`, where the compiled container is, and `cache:clear`
  is not enough.
- Document per operation with `openapi:`. Decorate `api_platform.openapi.factory` only for what an
  operation cannot express: paths API Platform cannot know about, or values that cannot be written
  in attribute arguments.
- `ApiMatchesDocumentationTest` validates **real responses** against the live `/openapi.json`.
- `pagination_partial: true` (no `COUNT(*)` unless asked), and `Accept-Language` is in the cache
  `vary`. `total` and `totalIsExact` appear and vanish together. The flag is `true` today;
  `ProductSource` reports it, and clients branch on it, not on the mode they asked for.

Full text: [api-platform.md](docs/implementation/api-platform.md)

### Content negotiation

- `ContentNegotiationListener` runs on `kernel.request`. **Version is asked first, on every route;
  format only where API Platform does not ask it.** On API Platform's routes
  `UnsupportedFormatExceptionListener` translates its bare 406, leaving anything that implements
  `ProvidesApiProblem` alone.
- What a route can serve decides which named type may waive a version. For a route with an operation
  (`_api_resource_class` and `_api_operation_name`) it is **read from that operation's
  `outputFormats`, never inferred**. The resource list applies to every other route and to an
  operation left with no format; only the documentation is left open. One of our own routes adds
  to it with `AlsoServedMediaTypes::DEFAULT` (the root: `text/html`), and both halves read the sum.
  A wildcard never picks a served type the same header refused with `q=0`, by name or by its `type/*` range.
  (The JSON entrypoint still answers in its version's vendor type, whichever JSON type won.)
- **No HTTP operation advertises an output format this deployment cannot encode:**
  `EncodableFormatsResourceMetadataCollectionFactory` strips it from API Platform's error
  operations and **fails the metadata build** for any other operation offering one. `html` counts
  as encodable, as it always did here. Input formats are deliberately untouched (`mergepatch` has
  no decoder). It decorates API Platform's formats factory by id; filter nowhere else.
- The resource list comes from the `api_platform.formats` parameter, never a copy. **Never use it to
  refuse a format on a route carrying `_api_resource_class` or `_api_respond`:** the listener skips
  its own format check there. `/validation_errors/{id}` carries neither, and is deliberately treated
  like our own routes.
- An unimplemented version is a 406, `api-version-not-supported` (distinct from
  `api-format-not-supported`). Only a concrete type the route can serve waives it; **a wildcard never
  does**.
- **An operation serves the intersection of the versions every module declares for it**
  (`DeclaresApiVersions`, keyed by **route name**; an undeclared operation serves every
  `ApiVersion`). Each set must hold the default, or the build fails, and a declaration naming no
  route fails the cache warmup. A known version outside the set is a 406, `api-version-not-available`.
  `/` publishes the versions every endpoint produces. **Nothing branches on the version while
  serializing yet**, so a declaration is a promise.
- Parse `Accept` only through `AcceptHeader`: it is a list of alternatives, `q=0` is a rejection,
  and media-range parameters are stripped.
- A route outside the versioned surface says so itself:
  `defaults: [UnversionedRoute::DEFAULT => true]` (`/health`).

**Read [content-negotiation.md](docs/implementation/content-negotiation.md) before touching any of
this.** Several plausible designs were tried and each broke a route family.

## Published names: one vocabulary for query parameters and response members

- Query parameters and response members are **camelCase**; headers follow HTTP's own style. Name a
  parameter for what it takes (`countMode`, not `count`).
- **An unknown parameter name is refused** in every environment, like an unknown value, once PHP
  kept it; an empty name or one nested too deep falls under the parsing-loss switch below.
  `expected.allowed` lists what that endpoint accepts.
- A module declares parameters with `DeclaresQueryParameters`; `QueryParameterRegistry` serves the
  union per operation, and core uses the same interface. A declaration names its operation, and the
  same one declaration governs what is accepted, what OpenAPI publishes (through a factory
  decorator, never `#[ApiResource]`) and what the module may read.
- Two modules claiming one name on one operation **fail the container build**. A wildcard prefix is
  refused: an API that accepts input it cannot describe cannot publish its contract. Headers are
  outside this mechanism.
- How a declared value reaches its module is **deliberately unsettled**; settle it against a real
  consumer.
- **What PHP's parser drops is refused too:** a repeated key and a parameter nested past
  `max_input_nesting_level`. `ParsingLosses` reads the server bag's raw `QUERY_STRING`, never
  `getQueryString()`, which Symfony normalises by parsing. It is on in dev and test only, unless
  `AJAJAJ_REFUSE_QUERY_PARSING_LOSSES=1`, so production also lets through a nameless value and a
  wrong spelling hidden by another value of the same name.

Full text: [query-parameters.md](docs/implementation/query-parameters.md)

## Errors: RFC 9457, a problem plus its `metadata`

- Every error is problem details: `type`, `title`, `status`, `detail` and `metadata` (always
  present, `{}` when empty). **`type` is the contract**: a relative `/errors/<slug>`, identical in
  every environment. `detail` is prose nobody parses.
- An exception gives its status and `metadata` (`ProvidesApiProblem`). **Its `type` and `title` are
  written only in its module's map** (`DeclaresProblemTypes`), keyed by `::class`, so renaming a
  class never changes either (only the debug-only `exception` member names the class). In `src/` a
  test fails on a missing entry. Elsewhere such an exception takes its nearest declared parent's
  type; with none, one made from its status, and logged. A class or slug declared by two modules
  fails the container build.
- `metadata.given` says where the bad input came from (`parameter`, `header`, `pointer`) and what it
  was; `metadata.expected` says what would be accepted. Name a location through `ProblemMetadata`'s
  factories (`forParameter()`, `forHeader()`, `forPointer()`), so no kind gets a second spelling;
  use the constructor only for what they cannot express, such as `extra`.
- Domain data goes in `metadata`, never at the top level. Qualify an ambiguous name by nesting
  (`product: { code }`), not `productCode` or a dotted key. Names use only letters, digits and `_`.
- `errors` is **only for several distinct failures**, each a whole problem, under a
  `request-has-several-problems` envelope with empty `metadata`. **A single failure is never wrapped.**
- `ProblemSchema` names no domain concept; a module documents its own types with
  `DocumentsProblemType`, one per type (to change one, decorate its service **by dotted id**;
  decorating a core class name replaces nothing in the docs). A second one, or one for an exception
  without its own map entry, compiles and fails only when the docs are generated, so `make ci` and
  the image build generate them (`bin/check-api-docs.sh`).
- **Debug is production plus members** (`exception`), never fewer or altered ones. The one
  difference: outside debug a 5xx `detail` is generic, because the message can carry credentials.

Full text: [errors.md](docs/implementation/errors.md)

## One clock, and the instant travels

- **Every instant comes from `Psr\Clock\ClockInterface`.** Never `new DateTimeImmutable()`,
  `time()`, `date()`, `NOW()`, `CURRENT_TIMESTAMP` or a driver's `now()`.
- **A query gets the instant as a bound parameter, never as SQL.** A `MockClock` cannot reach into
  the database, `NOW()` silently overrides `PriceContext`'s `at`, and two queries in one request can
  see two database instants.
- Entities take their creation time as a **required** constructor argument, and get any other
  instant passed in. `ProductFactory` is where the clock enters the catalogue. Tests use
  `Ajajaj\Tests\FixedClock` or `MockClock`.

Full text: [clock.md](docs/implementation/clock.md)

## Filtering is on resolved values, never on stored ones

- **A source filters and sorts a resolver-owned field only on what the resolver produced**, never on
  `variant.price.amount` or `variant.available`. Stored facts (`code`, `createdAt`) are filtered
  directly.
- Resolved values are **materialised**: a `Projector` walks and writes through `ProjectionWriter`
  ([docs/projection.md](docs/projection.md)). Never hand a source a query fragment or "connector".
  `ProductSource::matching()` returns identifiers and no Doctrine type: which engine filters is not
  assumed.
- A validity window is stored on the row and evaluated at read time against the bound instant. A
  stale projection may return the wrong set or order, but **must never be where a number a client
  sees comes from**, aggregations included.
- A batch resolver answers every subject it is given; only a **coordinate** may be absent.
- `Criteria::filterByResolved()` is separate from `filterBy()`, because a resolved value has a
  coordinate.
- A price filter is a free **range**, not a bucket, with bounds derived per result set.

Full text: [filtering.md](docs/implementation/filtering.md)

## Writes: merge-patch, and PUT only where offered

- `POST /products` creates and `PATCH /products/{code}` changes, as JSON Merge Patch: an omitted
  member preserves, `null` clears, `""` is a value. There is no DELETE.
- **PUT is RFC 9110 replacement, off unless `ajajaj.api.offers_put` is set** (one global,
  compile-time switch). Off, `OptInPutResourceMetadataCollectionFactory`, wrapping the metadata
  cache, drops every operation whose method is `PUT`, so route and OpenAPI vanish together and
  the router answers 405. On, the product becomes what POST would create from the body; a
  differing `code` or a missing required member is 422. Each verb refuses the other's media type
  with 415. Tell writes apart by operation name.
- Every write operation sets **`deserialize: false`** (otherwise absent and `null` silently merge)
  and reads through `MergePatchDocument`: ask `names()` / `clears()` before `value()`.
- `deserialize: false` also skips API Platform's 415, so `JsonMergePatchReader` checks the media
  type itself. PATCH needs **`read: false`** too (otherwise it 404s before the processor), and every
  write sets **`validate: false`**: the writer validates the entity and renders RFC 9457.
- A body's validation failures are **422** with `given.pointer` (`ViolationPointer`); 400 is for a
  body that could not be read.
- Traps: `{}` and `[]` decode to the same empty PHP array. A numeric-looking JSON key becomes an
  `int` array key, so validate a key's shape before using it as one.
- **A write never answers success for something it did not do.** When a loop over client input can
  run zero times, check separately whether the input could have named anything.
- Refused, never ignored: changing `code`, `currency` without `price`, unknown members. A future
  `PATCH /variants/{sku}` must carry **no `stock` member**, because stock is a ledger.

Full text: [writes.md](docs/implementation/writes.md), and [docs/write-api.md](docs/write-api.md)

## Idempotency: a key claimed atomically, and a stored answer replayed

- `POST /products` honours `Idempotency-Key`. An operation opts in with `AcceptsIdempotencyKey::KEY`
  in `extraProperties`; it is never inferred from the method.
- The claim is **one atomic step** (a Lua script: `HSETNX`, then `EXPIRE`), so not a
  `CacheInterface` pool. `complete()` and `release()` are compare-and-swap on the fingerprint, in
  one Lua script.
- A finished repeat is replayed, an in-flight one gets `423`, the same key on a different request
  gets `409`. Store `2xx` and `4xx`, never `5xx` or `3xx`. A reservation expires after five minutes;
  a stored answer lasts the full window.
- If the store is unreachable, a keyed request gets `503` and others are unaffected. Keep the
  `\Redis` lookup behind a **service locator**: it connects while constructing, and `lazy: true` is
  not enough.
- A key is at most 255 printable ASCII characters, refused rather than truncated. The fingerprint is
  method, path, media type and body, **not** the credential. Tests call
  `IdempotencyListener::fingerprintFor()` instead of recomputing it.
- It runs **below the firewall and authorization**. Per-request state lives on the **request**,
  never on the service. A replay draws no code from the sequence.
- `IdempotencyStore` is a seam; a reservation must expire far sooner than a stored answer. Tests use
  the real Valkey, with a fresh key per test, released in `tearDown()`.

Full text: [idempotency.md](docs/implementation/idempotency.md)

## Rate limit: per account, in the database or Valkey, between authorization and idempotency

- Every write declares `RateLimited::KEY` in `extraProperties`, `true` or a deliberate `false`, and
  a limited one requires a permission; `EveryWriteIsRateLimitedTest` fails otherwise. The key is
  the viewer's user id. The anonymous `/auth/token*` operations say `false`: there is no account to
  count. They still need a limit of their own (each login costs a password hash), not built yet.
- **Our own GCRA, not `symfony/rate-limiter`**, which reads `microtime()`. The default,
  `DoctrineRateLimiter`, needs only the database (portable SQL, a row lock per account); Valkey's
  Lua script is opt-in: repoint `ajajaj.api.rate_limiter` to `ajajaj.api.valkey_rate_limiter`
  (dev does, in `services_dev.yaml`). The instant comes from the clock as a parameter; only a
  Valkey key's expiry is on Valkey's clock, and it outlives the state by a whole interval.
  Off is wiring as well: repoint the alias to `ajajaj.api.unlimited_rate_limiter`, never an env switch.
- `kernel.request` priority 5, **above idempotency (4) by necessity**: below it a 429 would be
  stored under the key and replayed for the retention window. A replay and a `423` therefore
  count against the budget.
- Valkey unreachable or refusing the script (or, in the database, a deadlock or lock timeout):
  the write runs and an error with the cause is logged (fail open, unlike idempotency's 503);
  Valkey's connect and each read give up after 0.5 s. The database limiter must run outside any
  transaction, as at `kernel.request`. Of
  Symfony's connection errors only a failed connect fails open: a `VALKEY_URL` it refuses to
  parse, or a database index out of range, is thrown. A wrong host, password or sentinel master
  name cannot be told from an outage, so it fails open.
  `RateLimiter` is a seam with its own connection service.
- The test environment allows 5 writes per 60 seconds; a test writing more with one account
  freezes the clock with `mockTime()`.

Full text: [rate-limit.md](docs/implementation/rate-limit.md)

## Permissions: a generated vocabulary, declared by the module that owns it

- A permission is `module.resource:operation` (`catalogue.product:write`), generated per resource by
  `CrudPermissions::for()`, never hand-written one by one.
- `Permission` is a class: use `equals()` and `satisfies()`, never `===`. Wildcards are ordinary
  permissions with no special branch. `$held->satisfies($required)` is asymmetric: a narrow
  permission never satisfies a wildcard requirement.
- A module declares through `DeclaresPermissions`, core included. Two modules claiming one name
  **fail the container build**; every guard in `PermissionRegistryPass` throws rather than skips.
- The vocabulary is **closed**, and never validated against what anything requires: removing a
  plugin must not make existing roles unloadable.

Full text: [permissions.md](docs/implementation/permissions.md), and [docs/auth.md](docs/auth.md)

## Authorization: an endpoint names a permission, and the answer is a row

- Every product write (POST, PATCH, and PUT where offered) requires `catalogue.product:write`.
  Catalogue reads, `/`, `/openapi.json`, `/health` and the token endpoints `/auth/token` and
  `/auth/token/refresh` are public **by decision**.
- The requirement travels on the operation as `RequiresPermission::KEY` in `extraProperties`. **Do
  not use API Platform's `security:`**, and never name a role.
- `PermissionListener` resolves the operation from `_api_resource_class` and `_api_operation_name`.
  **`_api_operation` is not set yet at `kernel.request`, so reading it silently authorizes
  nothing.**
- 401 (`authentication-required`) and 403 (`permission-denied`) are different answers.
- The firewall must stay `lazy: true` (otherwise the public catalogue answers 401), and `/health`
  and `/auth/token*` stay `security: false`, not `PUBLIC_ACCESS` (a refresh sends the expired
  access token along). `AccessTokenAuthenticator::supports()` returns `false`,
  **never `null`**.
- An access token is an ES256 JWT naming only the user (`sub`, `iat`, `nbf`, `exp`), 10 minutes,
  from `POST /auth/token`. **Never put roles or permissions in it**: they are read per request, so a
  revocation works before expiry. Lexik holds the keys; `JwtAccessTokens` signs with lcobucci/jwt
  and the application clock (Lexik's released encoder judges expiry by `time()`). Keys come from
  `bin/generate-jwt-keys.sh`, **never `lexik:jwt:generate-keypair`**: its ES256 key is secp256k1.
- `/openapi.json` publishes the `jwt` bearer scheme, so Swagger UI can authorize. An operation that
  requires a permission names it in its `openapi:` `security`; a test fails when the two disagree.
  **No `example:` on a value that must be unique per request**: Swagger UI pre-fills it. The
  dialog's own form (`public/swagger-ui/access-token-login.js`) never passes the e-mail or password
  to the dialog's state, which `persist_authorization` stores.
- A refresh token is opaque (`ajajaj_…`, only its SHA-256 stored), 7 days, spent by each refresh;
  a spent one presented again revokes its whole chain. Every refused token request is one
  `credentials-rejected`, and nothing sent to `/auth/token*` is echoed into a problem.
- The first admin is `ajajaj:admin:create`; the `super-admin` role is a `basic-data` migration.
  Never put a credential in a migration.
- The flattened permission set is not cached, by decision ([docs/auth.md](docs/auth.md)); on a
  resident service it would be the next request's identity.
- `kernel.request` order: negotiation, then firewall, then authorization, so an unserveable `Accept`
  with no credential is a 406. The authorization and idempotency listeners have **hand-written
  priorities**, an exception to relative ordering. **Do not replace one with `after: firewall`:**
  the ordering pass emits one block per event, so negotiation would be dragged below the firewall
  too. `ListenerAnchor::Firewall` and a test pin the bounds. A plugin's `kernel.request` listener
  that reads the viewer has the same constraint, and declares it the same way.

Full text: [authorization.md](docs/implementation/authorization.md)

## Locale: negotiated against the table, and spelled the way it is stored

- A request's locale is **`RequestedLocale`**. Never call `getPreferredLanguage()` yourself, **even
  with the served list**: it never reports a miss (it answers with the first row) and its prefix
  match is directional.
- Negotiate against the served locales (`ServedLocales` is the one reader of the locale table),
  narrow to the base language longest form first, and treat a miss as the shop default. Return the
  **hyphenated** form: Symfony hands back underscores. Skip `q=0`, compared in the spelling
  `getLanguages()` produces.
- When seeding locales, persist the default **last**, so a first-row fallback cannot pass by
  coincidence. Not every existing seeder does.
- A cache key must fold the spellings it accepts (`de-AT`, `de_AT` and `DE-at` are one key).

Full text: [locale.md](docs/implementation/locale.md)

## The pipeline knows who is asking, and the cache key says so

- `PipelineContext` takes a **required** `Viewer`: a value built per request by
  `ViewerResolver`, never a "current user" service. The context holds the pipeline's **only
  per-request state**; hooks and the runner keep none.
- `PipelineCacheKey` is a published contract that **nothing consumes yet**. Keep its properties: the
  viewer always in (anonymous is a literal), permissions included and hashed, components
  length-prefixed rather than joined by a separator, filters and multi-values sorted with
  `SORT_STRING` while sort order is left alone, the locale bounded and normalised (both `-` and
  `_`), and the key itself not hashed.

Full text: [pipeline-cache-key.md](docs/implementation/pipeline-cache-key.md)

## Stock: availability now, quantity later

- `AvailabilityResolver` answers **can this be sold**, never how many. Do not add `quantity()`:
  counting will be a separate interface, with the ledger as another implementation.
- `Availability` has four cases; the P0 flag implementation returns two, and all four are published.
  It is a string enum, never a boolean or a count, and its documented cases are asserted against
  `Availability::cases()`.

### Filtering by it: `?availability=`, and what the name settles

- It names states (`?availability=in_stock,on_backorder`), several are a union, and **there is no
  default filter**. One unknown state refuses the whole filter; a valid state that matches nothing
  is an empty page.
- It filters the **projection**, never `product_variant.is_available`, which is why it needed no
  migration and no new resolver.

Full text: [stock.md](docs/implementation/stock.md)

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

- Every entity uses `Ajajaj\Doctrine\IdentifiableEntity` (a UUIDv7 key generated by PostgreSQL, and
  `created_at`). An entity with a real natural key (`Locale.code`) keeps that instead.
- So `getId()` is null until `persist()`, which asks the database for it; a non-null id does not
  mean the row is written. `created_at` is a column set in the constructor, never decoded from the
  id. Put no `options: ['default' => …]` on either column.

Full text: [entity-identity.md](docs/implementation/entity-identity.md)

## Code style and static analysis

```bash
make static          # every check: composer validate, YAML lint, no final, ECS, schema validate, PHPStan, composer audit
make fix             # rewrites: ECS formatting, then Rector's safe rules
make preview-rector  # what `make fix` would change, without changing it
```

- `make ci` runs `make static`, so a tool added to `static` is a tool CI runs.
  `doctrine:schema:validate` is the only check for mapping drift.
- **PHPStan is at level 9**, with nothing ignored in `src/`: narrow `mixed` where it enters. Shrink
  `phpstan-baseline.neon`; never lower the level. The container XML is under `build/`, not
  `var/cache/`; pointed wrongly, `phpstan-symfony` silently weakens.
- **`assert()` is live in dev and test** (compiled out in prod), so an assert written to narrow a
  type is an executable claim.
- ECS enforces PER-CS 2.0 and little else.
- Rector is not part of `make static`. Its skip list in `rector.php` is deliberate: do not remove an
  entry without reading why. Among them, `!== null` must not be rewritten into `instanceof`.
- `src/Rector/` stays excluded from service discovery.
- There is **no JS/TS toolchain, by decision** (the core is API-only). If that changes, pick Biome
  before the first file, unless a framework choice forces otherwise. The one script of our own,
  `public/swagger-ui/access-token-login.js`, extends Swagger UI's Authorize dialog and needs no
  build. The owner decided it gets **no Biome** (2026-12-07). A second script of our own, or
  JavaScript that needs a build or a package, reopens the question.

Full text: [static-analysis.md](docs/implementation/static-analysis.md)

## Tests and fixtures

```bash
make ci          # everything, from nothing — what to run before pushing
make test        # phpunit alone
make fixtures    # purge and reload the development catalogue
make migrate     # apply pending migrations
```

- `make ci` starts from zero and ends with `warm-prod-cache` and `check-api-docs`, which are tests,
  not cleanup.
- PHPUnit, Foundry and DAMA. `tests/bootstrap.php` builds the schema once **by running the
  migrations**, not `schema:create`.
- Fixtures are in `src/<Module>/DataFixtures/` and load with `doctrine:fixtures:load`. **There must
  be no wrapper command:** the guard is that the fixtures bundle is registered for dev and test
  only. Factories are in `tests/Factory/`.
- Fixture data is shaped like the real shop, and one product is half-translated on purpose.

Full text: [tests.md](docs/implementation/tests.md)

## Published documentation: quoted, checked, and kept apart from `docs/`

- `documentation/` is what a shop or plugin author reads (how-to and reference); `docs/` is the
  decision record. Never copy one into the other.
- **A code block in `documentation/` is quoted, never typed:** a `<!-- snippet: path[#region] -->`
  marker names a file under `tests/Docs/Example/`, written to be copied and tested beside it.
  `make sync-doc-snippets` refills; the suite fails on drift, and on a block with no marker
  right above it. Never quote a test's own fixture.
- A reference page lists exactly the declared problem types, query parameters and code
  sequences: a new one needs a row, or `ReferencePagesTest` fails. Do not copy what `/openapi`
  publishes.
- `make ci` runs `check-doc-links` (lychee offline: files and `#anchors`) and `check-doc-badges`
  (`Added in vX.Y` must name a released minor of this major; none exists yet). External links
  are a weekly workflow; a dead source in `docs/` stays cited, as code, with the date.
- A shop is to serve `documentation/` itself at `/manual`, as HTML rendered per request and
  cached, in dev or when configuration enables it. A JSON request to `/manual` is not for the
  manual: it reaches whatever API endpoint is there.

Full text: [documentation.md](docs/implementation/documentation.md)

## Worker mode is not optional context

- The Docker stack runs FrankenPHP in worker mode: **the kernel boots once and stays resident**
  (the shared-hosting floor of `docs/cheap-hosting.md` does not, and the rules hold for both).
  Per-request state in a static or a long-lived service leaks into **another customer's** request.
  Listeners and services are stateless; state travels in the objects passed through them.
- Avoiding `static` is not enough. A shared service that memoises anything read from the
  **database** implements `ResetInterface` and clears it in `reset()`. Memoising a fact about a
  class or the compiled container needs no reset.

### The rule is enforced at compile time, not left to reviewers

`WorkerStateGuardPass` fails the build over a mutable instance property of a reachable
shared service, and a mutable **static** property of any concrete class the container registers, a
parent's `private` ones included. `readonly` passes (prefer it), and so does a reachable shared
service implementing `ResetInterface` and tagged `kernel.reset`, as `autoconfigure` tags it. `#[SafeToKeepBetweenRequests]` exempts one property or, on
a class, all of it: you decided any following request can safely reuse what is kept. Every class
below one flagged that way must be flagged too, by attribute or config, with it or with
`#[NotSafeToKeepBetweenRequests]`, which checks all but what a safe parent keeps `private`.

It checks the **project's own code**: anything under `Ajajaj\`, plus any class file outside
`vendor/`. The `ajajaj_state_guard` configuration includes or excludes more. Which rule wins and
what the guard cannot see: [worker-state-guard.md](docs/worker-state-guard.md).

### Tests do not reboot the kernel between requests

`WorkerModeWebTestCase` calls `disableReboot()`. A test that needs a cold kernel calls
`enableReboot()` and says why. This setting alone does not find leaks.

Full text: [worker-mode.md](docs/implementation/worker-mode.md)

## `final` is forbidden

**Do not write `final` on a class or a method.** Not in `src/`, not in `tests/`, not on a value
object that "will never be extended". `make static` fails on one (`make check-no-final`).

The reason is operational rather than theoretical. Every encounter with a `final` vendor class in
this codebase's neighbourhood has cost time and produced nothing: a bug in a dependency that could
have been fixed by extending one class instead needs `symplify/vendor-patches`, which pins a patch
to a file's exact contents and breaks on the next upgrade. `final` protects a design assumption
the author cannot verify, at the cost of the one escape hatch a downstream integrator has. This
core is explicitly built to be extended and re-pointed by shops and plugins, so shipping it sealed
contradicts the whole premise — and a plugin author hitting a `final` in *our* code will reach for
exactly the vendor-patch workaround we have sworn off.

Use `@internal` on a docblock to say "not part of the published contract" — it documents the
intent without removing the ability to work around a bug at 2 a.m.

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

Keep these notes true: when a change makes a sentence in `docs/implementation/` or in this file
wrong, fix it in the same change.

`docs/` is written by a parallel session as well as this one. Prefer adding a new document or a
clearly-marked section over rewriting someone else's analysis.
