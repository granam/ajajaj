# CLAUDE.md

Guidance for Claude Code working in this repository. Project intent is in [README.md](README.md);
the reasoning behind the decisions below is in [docs/](docs/) and should be read before overturning
any of them.

## Code rules

### Interface first, always

**Anything a caller reaches by type is defined as a PHP interface first, then a class implementing
it.** That covers services, connectors, adapters, data sources, repositories, and anything a plugin
might replace or decorate.

```php
interface ImageStorage
{
    public function store(ImageSource $source, ImagePath $path): StoredImage;
}

final class S3ImageStorage implements ImageStorage { /* … */ }
```

Type-hint the interface everywhere; never the implementation. The reason is specific to this project
rather than general good taste: the whole core is designed to be extended and re-pointed — a data
source swapped from Doctrine to OpenSearch, image storage swapped from local disk to S3, a price
resolver replaced by one reading a supplier API. A concrete class in a constructor signature is a
seam that cannot be used.

Value objects, entities, enums, exceptions and DTOs are exempt — they hold state or identity, not
behaviour that anyone would want to substitute.

**So are kernel and Doctrine event listeners, and this is a correction rather than an oversight.**
The rule used to name them, and not one of the six in `src/` has ever implemented an interface. A
listener is not reached by type: the dispatcher holds it by service id, and replacing one means
repointing its tag — which an interface neither helps nor records. Writing one would produce a
type nothing type-hints, which is the dead weight the service-ID section warns about. The same goes
for a decorator, reached through `decorates:`.

**Pipeline hooks are the opposite case and do keep their interface**, because `PipelineHook` is what
`_instanceof` tags and what the ordering graph names — there the interface *is* the registration.

### Service IDs are snake_case with dots

**Every Symfony service is registered with a `snake_case.dot.notation` ID**, and referenced by that
ID from non-PHP config. That half is universal — 45 of 45. Add an FQCN → dotted `alias:` so
type-hint autowiring still works:

```yaml
ajajaj.catalogue.image_storage:
    class: Ajajaj\Catalogue\Image\S3ImageStorage
Ajajaj\Catalogue\Image\ImageStorage:
    alias: ajajaj.catalogue.image_storage
```

**The alias names whatever a caller would type-hint, which is not always an interface.** Of the 45
services, 19 are aliased on an interface, 24 on their own class, and 2 carry no alias — and the
split is not laxity, it follows from how each is reached:

- **On the interface**, whenever the service is a *seam* something may re-point: `ProductSource`,
  `ProjectionWriter`, `PriceResolver`, `IdempotencyStore`. This is the case the rule above is
  written for, and the alias is what makes the swap one line.
- **On its own class** where substitution is not by type at all. A listener is replaced by
  repointing its tag, a state provider or processor is resolved by API Platform from a tagged
  locator, and a declaration class (`CatalogueQueryParameters`, `CataloguePermissions`) *does*
  implement an interface — but that interface is a tag marker gathered by `!tagged_iterator`, so
  aliasing it would name one member of a set nobody wants one member of. The alias still earns its
  place: a test or a decorator fetches the thing by type.
- **No alias** when nothing should autowire it. `ajajaj.api.idempotency.valkey` is a `\Redis`
  reached through a service locator by id, and aliasing a vendor class would offer the raw
  connection to the whole application — the opposite of the isolation the locator buys. A decorator
  (`ajajaj.api.problem_schema_open_api_factory`) is the other case: it is reached through
  `decorates:` and never by type.

The question to ask is therefore *"how would a caller name this?"*, not *"does it have an
interface?"* — an alias nobody could type-hint is dead weight, and one on a vendor class is a leak.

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
| Listener and decorator order is relative (`after`/`before`), never numeric priority; a vendor listener is named by an **anchor** | [docs/listener-ordering.md](docs/listener-ordering.md) |
| Compile the whole listener graph; gate activation at runtime | [docs/determinism-and-activation.md](docs/determinism-and-activation.md) |
| Pipeline hooks (mutable, P0) ≠ notification events (fire-and-forget, P2) | [docs/pipeline-hooks.md](docs/pipeline-hooks.md) |
| A Render hook reshapes each resource; it may never change the page's **membership** — enforced in dev/test, opt-in in prod | [docs/pipeline-hooks.md](docs/pipeline-hooks.md) |
| Writes distinguish `absent` ≠ `empty` ≠ `explicit clear` | [docs/priorities.md](docs/priorities.md) |
| PATCH is JSON Merge Patch; there is **no PUT**, and no DELETE | [docs/write-api.md](docs/write-api.md) |
| `Idempotency-Key` is honoured: replay a finished repeat, `423` an in-flight one, `409` a reused key | [docs/write-api.md](docs/write-api.md) |
| The idempotency store is a **seam**; Valkey is the default, not the contract | [docs/write-api.md](docs/write-api.md) |
| A request body's failures are 422s addressed by JSON Pointer | [docs/write-api.md](docs/write-api.md) |
| Stock is an **append-only ledger**, not a mutable quantity | [docs/priorities.md](docs/priorities.md) |
| P0 stock answers availability only; quantity is a later interface | this file, below |
| An availability filter names states, unions them, and defaults to none | this file, below |
| Sources filter on **resolved** values, never on stored columns | this file, below |
| Resolved values reach the filter engine through a **projector**, never a connector | [docs/projection.md](docs/projection.md) |
| A validity window is **evaluated at read time**, never projected away | [docs/projection.md](docs/projection.md) |
| A batch resolver answers **every subject**; only a *coordinate* may be absent | [docs/projection.md](docs/projection.md) |
| Query parameters are **declared by their module**; the accepted set is the union | this file, below |
| Every instant comes from the clock; SQL gets it as a bound parameter | this file, below |
| API at the root, no `/api` prefix; version via `Accept` header | [README.md](README.md) |
| Version is negotiated on every route; format only where API Platform does not | this file, below |
| Migrations are Nextras SQL; a diff obeys `migrations/ignored.sql` | this file, below |
| The migration runner is a **seam**; nextras is the default, not the contract | [docs/database-engine.md](docs/database-engine.md) |
| Code sequences are **declared and migrated**, never filtered or ignored | this file, below |
| One `User` holds credentials; `AdminUser` and `Customer` are separate profiles | [docs/auth.md](docs/auth.md) |
| Permissions are **code**, roles are **data**; an endpoint never names a role | [docs/auth.md](docs/auth.md) |
| Scope belongs to the **role assignment**, not the permission | [docs/auth.md](docs/auth.md) |
| The permission vocabulary is **generated, declared per module, and closed** | this file, below |
| Catalogue reads are public; writes name a permission, never a role | this file, below |
| The pipeline carries the **viewer**, and a cache key folds it in | this file, below |
| The first admin is a console command; the `super-admin` role is a migration | this file, below |
| Negotiation answers before authorization; the firewall sits between them | this file, below |
| A build resolves no unpinned remote package; a pin alone is not enough | [docs/reproducible-image-builds.md](docs/reproducible-image-builds.md) |
| PostgreSQL is the committed engine; every place it binds is a seam | [docs/database-engine.md](docs/database-engine.md) |
| Seams are verified on MariaDB only, out of tree, and never on the PR check | [docs/engine-seam-verification.md](docs/engine-seam-verification.md) |
| Published docs are versioned per major, on the code branch | [docs/public-documentation.md](docs/public-documentation.md) |
| Doc snippets are **extracted** from tested fixtures, never executed as markdown | [docs/public-documentation.md](docs/public-documentation.md) |
| The anonymous catalogue is **shared-cacheable**; the key is resolver dimensions | [docs/http-caching.md](docs/http-caching.md) |
| No `ETag` until a shared cache can revalidate one; compress before validating | [docs/etag-and-conditional-requests.md](docs/etag-and-conditional-requests.md) |

## Symfony: LTS only

**This project tracks Symfony LTS releases, currently 7.4** — bug fixes to November 2028, security
to November 2029. Do not upgrade to a non-LTS branch, and do not let a Flex recipe or a
`composer require` quietly pull one in: check `extra.symfony.require` after any dependency change.

The reason is the project's own timeline. This core is meant to be maintained for years and
eventually deployed by other people; `what-people-say.md` found that **upgrade burden is what kills
cores**, and that pain concentrates in the framework and extension layers. A branch that loses
support in a year buys features we do not need at a cost we would keep paying. Symfony 8.1 was the
initial install and was moved off deliberately.

### The `symfony/doctrine-bridge < 7.4.14` pin is gone, with its cause

It was a workaround for `DoctrineDbalCacheAdapterSchemaListener` calling
`GenerateSchemaEventArgs::setSchema()`, which `doctrine/orm` guards behind an API DBAL has not
released — every schema command threw before doing any work
([symfony/symfony#64617](https://github.com/symfony/symfony/pull/64617)). Those commands were
Doctrine Migrations' `diff`. Nextras generates a diff through `SchemaTool` directly and never
raises that event, so the constraint had nothing left to protect and the bridge tracks `7.4.*`
again. Verified on 7.4.16, not assumed.

## Migrations: Nextras, and an `ignored.sql` for what a diff must not touch

**Migrations are timestamped SQL files run by `nextras/migrations`, not Doctrine Migrations.**
`migrations/structures/` holds schema, `basic-data/` holds data every environment needs, and
`dummy-data/` is unused. The same stack as other projects the author works on, so the workflow
transfers.

**Everything that migrates goes through `Ajajaj\Migrations\MigrationRunner`, and nextras is
one implementation of it.** The commands are ours — `ajajaj:migrations:continue`, `:reset`,
`:create` — so `tests/bootstrap.php`, the Makefile and `bin/check-missing-migrations.sh` all
resolve through `ajajaj.migrations.runner`, and a port repoints that one id.

The reason is narrower than "abstraction is good": nextras ships drivers for `mysql` and
`pgsql` only, and its bundle resolves the driver against a **compile-time map** holding just
those two. That driver is not about anyone's migrations — it is how the runner creates and
locks its *own* bookkeeping table — so on SQL Server or SQLite nothing could apply a single
migration, whatever the SQL said. Nextras stays the default and the recommendation for
PostgreSQL and MySQL; it is simply no longer welded to every caller.

**This alone does not make a port cheap.** The migration files are raw PostgreSQL and nothing
renders them per platform, so a port still hand-writes the whole set — the larger half of the
work, and a separate concern. What the seam buys is that the *runner* stops being a fork.

```bash
make migrate                   # apply what is pending  (ajajaj:migrations:continue)
make migrations-diff           # write a migration for entity changes, then rename it
make check-missing-migrations   # fail if an entity change has no migration
```

The reason for the switch was **`ignored.sql`**, which Doctrine Migrations has no equivalent of.
`StructureDiffGenerator` subtracts the statements in that file from every generated diff, so a
schema object the ORM cannot know about stops reappearing as a proposed `DROP`. Ours was the
catalogue's code sequences: `SequenceCodeGenerator` creates them at runtime and maps them to no
entity, so SchemaTool called each one an orphan and emitted `DROP SEQUENCE product_code_seq
CASCADE` into every generated migration. Applying that stops product creation dead.

**The file is now empty, and that is the finished state** — see the code-sequence section below.
Subtracting the `DROP` kept it out of migrations but left `doctrine:schema:validate` failing on
every database that had created a product, so the exclusion was traded for a description. The
option stays configured because the next such object may be one we genuinely cannot describe.

**The file holds bare statements and no comments.** It is split on `;\n` and matched against the
generated SQL by whole-string equality, so a comment line becomes part of the statement, matches
nothing, and silently ignores nothing — the failure is invisible, because the result looks exactly
like a diff that had nothing to ignore. Explanation goes in `config/packages/nextras_migrations.yaml`
instead. Verified by parsing the file, not by reading the option's name.

**The runner's own bookkeeping is excluded by `schema_filter`, not by `ignored.sql`.** The
`migrations` table and its `migrations_id_seq` are not entities either, so they would drift in as
proposed drops as well; `doctrine.dbal.schema_filter` hides them at the source. That keeps
`ignored.sql` meaning "exceptions this project chose", rather than mixing them with the tool's own
furniture. Note the sequence needs naming separately — the filter matches asset names, and a
table's sequence is a separate asset.

**`make check-missing-migrations` is the guard that makes this safe**, and it runs in `make ci`. It
resets the test database from the migration history, asks for a migration, and fails if the
generated file is non-empty — an entity change nobody wrote a migration for.
Borrowed from a script that guards several of the author's other projects.

The trap it introduces, learned in those projects: schema an SQL migration adds but the mapping does not
declare — an index, most often — is proposed for dropping on the next diff and fails the check.
Declare it on the entity too.

### Code sequences are declared, so the schema tooling can be believed

`SequenceCodeGenerator` draws product codes from a PostgreSQL sequence and creates it with
`CREATE SEQUENCE IF NOT EXISTS` at runtime. Because it maps to no entity, Doctrine called it an
orphan: `doctrine:schema:validate` failed with `DROP SEQUENCE product_code_seq CASCADE` on every
database that had ever created a product — which is every real one — and executing that drop stops
product creation dead.

**A module declares its sequences (`DeclaresCodeSequences`) and a migration builds them.**
`CodeSequenceSchemaListener` adds each declared prefix to the schema Doctrine expects, so the
validator and `schema:update --dump-sql` both describe the database that actually exists.

**Describing beats filtering, which is why `schema_filter` was refused here.** The filter would
silence the command just as well, but it says the object does not exist rather than that it is
expected — so a *genuine* problem with that sequence would be invisible too. That is the line
between the two mechanisms: `schema_filter` hides the migration runner's own furniture, which is
another tool's business; this is ours.

**The `IF NOT EXISTS` at runtime stays, and is not redundant.** It is what keeps an
as-yet-unmigrated database creating products instead of erroring; the migration is what lets
Doctrine expect the sequence. Neither is load-bearing alone.

**The cost, paid deliberately:** a new prefix now needs a migration, which the generator's original
comment argued against — *"a new prefix is a code change, and requiring a migration for it would
make adding one a deployment."* That property was already gone: a prefix has to be declared in code
to be expected, and shipping that declaration *is* a deployment. So the migration adds a file to
the same release rather than a new class of work.

Both halves rot independently and each is tested (`tests/Catalogue/Code/CodeSequenceSchemaTest.php`):
a declared sequence Doctrine does not expect brings the old failure back, and one no migration
builds makes a correctly-migrated database report itself out of sync — the same false alarm from
the other direction. Verified by removing each half and watching the matching test fail.

**`make check-empty-migrations` guards the other direction**, and also runs in `make ci`: a
committed migration that runs no SQL. The two find different failures and neither finds the other's
— one is an entity change with no migration, the other a migration with no change.

It matters because `make migrations-diff` writes a file whose name has to be changed by hand, so one
committed before it was filled in — or emptied later by a bad merge — records itself as executed and
is then skipped forever, on every database that saw it. Nextras refuses to run an empty migration at
all (`SqlHandler::execute()` throws "… is empty"), so without this the failure lands on the first
deploy that reaches the file instead of on the pull request.

**"Empty" means what the runner means by it, which is not "zero bytes".** A file of nothing but
comments is empty; a comment above a real statement is not — and this project writes migrations with
long comment headers, so a size or line-count check would be wrong in both directions.
`bin/list-empty-migrations.php` therefore reuses the `$space` pattern from Nextras'
`BaseDriver::loadFile()` verbatim rather than inventing a second definition, and a file consisting
only of that runs no query. Verified against the runner: a comment-only migration is flagged by this
check *and* rejected by `ajajaj:migrations:reset`, and the comment-headed real migration in
`migrations/structures/` passes both.

It reads files and nothing else — no database, no container — which is why it is a separate target
rather than another line in `check-missing-migrations`.

Ported from another Symfony project, the only one of the author's projects compared that checks
this direction. Its implementation does not transfer: that project is on Doctrine Migrations, so it
reflects a `Version*.php` class and inspects the body of `up()`. Only the idea carries over.

## PostgreSQL is committed, and every place it binds is a seam

**PostgreSQL is the engine this core targets**, and that is a decision rather than a default
nobody revisited — see [docs/database-engine.md](docs/database-engine.md), which is also the
list a port works from. It is not re-litigated per deployment, and we do not test against
another engine.

**What is promised is that a port is tractable, not that it works.** Three things a port
supplies, and nothing else: its own migration set, an `EntityIdGenerator`, and a
`CodeGenerator`. `src/` was audited for this rather than assumed — it holds exactly three raw
SQL statements, all inside those last two.

**The reason we do not simply support several engines** is that a core supporting the weakest
one can only publish the weakest contract. Both bindings are *reasoning*, not syntax:
`SELECT uuidv7()` exists because one database has one clock and we run several FrankenPHP
containers, and `nextval` is used because it never returns a value twice even when the
surrounding transaction rolls back. MySQL has neither, so a port there gives up a guarantee —
which is a decision for whoever makes it, not one to pre-emptively take on their behalf.

**The migration set moves by env var; its driver moves by config.** `AJAJAJ_MIGRATIONS_DIR`
replaces the whole set — verified, `ajajaj:migrations:reset` then runs only what it finds there — but
`nextras_migrations.driver` must stay a literal, because the bundle resolves it against a
compile-time map of driver classes and an env-var placeholder fails container compilation
outright. The two must move together, or the runner builds its own bookkeeping table in the
wrong dialect. `migrations/ignored.sql` and `doctrine.dbal.schema_filter` belong to the
*PostgreSQL* set, and `make check-missing-migrations` only ever validates the engine it runs
against.

**Identity is the subtle one.** `IdentifiableEntity` names a **service id** — not a class —
in `#[ORM\CustomIdGenerator]`, which works because DoctrineBundle autoconfigures
`doctrine.id_generator` onto every `AbstractIdGenerator` and decorates the mapping driver to
resolve the attribute against that locator.

Most ways of breaking that fail loudly, and knowing which is which is the point: because the
attribute holds a string that is not a class, anything removing the service from the locator
makes the ORM's fallback `new $definition['class']()` throw `InvalidCustomGenerator` on the
first persist. The one silent failure is the mapping drifting *back* to a class name — the
ORM then constructs it, which on PostgreSQL is the right generator anyway, so ids stay
correct while every substitution is ignored. That is what the test pins, by asserting the
attribute's value verbatim and that it is not a loadable class name. The metadata cannot tell
the two paths apart afterwards, because DoctrineBundle's factory consumes the evidence and
restores the ORM's own values before a test can look.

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

**Content negotiation happens in a `kernel.request` listener, for every route at once.**
`ContentNegotiationListener` asks two questions before anything else can answer: is this a
version we implement, and is this a media type we can produce. Both were previously answered
per-route and disagreed. `ApiVersionNegotiator` had exactly one consumer — the entrypoint
controller — while the catalogue routes are API Platform operations whose own negotiation runs
first inside `ContentNegotiationProvider`; so an unknown version published
`unsupported-api-version` on `/` and a bare `not-acceptable` with empty `metadata` on
`/products`. Both were 406, which is why the divergence was invisible to a client branching on
`status` — but this API tells clients to branch on `type`, and there the same request got two
unrelated answers, with the supported media types reaching the client only through `detail`,
prose RFC 9457 forbids parsing. The entrypoint had the mirror-image bug: it negotiated no
format at all and answered `Accept: text/csv` with 200 and a JSON body.

Negotiating in a listener rather than translating the framework's `NotAcceptableHttpException`
afterwards is what makes the answer uniform for routes that do not exist yet — an endpoint
added tomorrow inherits it without its author knowing the class exists. Translation would also
have to infer from a message whether a given 406 was about a version or a format.

**Version is asked before format, and the order carries meaning.** A client naming
`application/vnd.ajajaj.v9+json` has also named a media type this API cannot serve, so format
negotiation alone would refuse it as an unsupported *format* — true and useless, since the
remedy is to name a version that exists and a list of media types does not say that. Asking the
narrower question first is what lets each failure describe itself, and the two are separate
published types (`unsupported-api-version`, `unsupported-api-format`) because their remedies
differ.

**Version is asked on every route; format only where nothing else asks it.** This asymmetry is
the part that is easy to get wrong, and getting it wrong breaks the API in a way tests over the
catalogue alone do not see. *Which* media types are acceptable differs per route family — a
resource negotiates against `formats`, the documentation against `docs_formats`, an error
against `error_formats`. A listener imposing the resource list on every route therefore refuses
the API's own documentation (`text/html` on `/docs`) and its own error type
(`application/problem+json`), which is worse than the inconsistency it set out to fix. So API
Platform keeps deciding format on its own routes, and `UnsupportedFormatExceptionListener`
translates its bare `NotAcceptableHttpException` into `unsupported-api-format` afterwards — the
decision stays where the knowledge is, and only the vocabulary is ours. That listener must
exclude anything already implementing `ProvidesApiProblem`: `UnsupportedApiVersion` extends the
same framework class, so a check for `NotAcceptableHttpException` alone rewrites a version
problem into a format one and undoes the whole distinction.

Version is different, and *is* asked everywhere: no framework negotiates it, and answering it
uniformly is the entire point.

**A route outside the versioned surface says so on itself**, via
`defaults: [UnversionedRoute::DEFAULT => true]`. `/health` is the case: its consumers are Docker
healthchecks and Kubernetes probes, which cannot negotiate and must not start failing because
the API gained a version — a probe sending `Accept: text/csv` would otherwise get a 406 and mark
the container unhealthy. Declared on the route rather than listed inside the listener, so the
exemption cannot outlive a rename.

**`Accept` is parsed once, in `AcceptHeader`, because both negotiators got it wrong differently.**
It is a list of *alternatives*, so a client offering a version we lack alongside one we have is
asking for something we can serve; matching the raw header with a regex saw only the first
vendor type and decided the outcome by the order the client happened to write them in. And
RFC 9110 §12.5.1 makes `q=0` an explicit rejection, which `willdurand/negotiation` reads as the
weakest preference — so `application/json;q=0, text/csv` was answered with JSON and a 200, a
body the client had said it would not take. Symfony's `getAcceptableContentTypes()` does the
q-value sorting but **does not strip media-range parameters**, so `*/*; charset=utf-8` (what
PhpStorm sends) comes back with the parameter attached and matches nothing; stripping happens
here too, once, rather than as a wildcard retry in each caller.

**Only a type the route can serve waives a version the client named, and a wildcard never
does.** A version we do not implement is a 406 rather than a silent downgrade — but a
non-vendor type listed beside it used to waive that, whatever the type was, so a trailing
`*/*` answered `application/vnd.ajajaj.v9+json, */*` with 200 and v1 output, as did
`v9+json, text/html;q=0.9, */*;q=0.8` — the header a browser sends. Since curl, Postman,
Guzzle, `requests` and every browser append a wildcard unless told otherwise, the guarantee
held for a hand-written header and lapsed for very nearly every real client.

Three acts the header spells alike. `application/json` on a resource route is a media type the
client typed and we serve, so listing it beside v9 genuinely offers an alternative — that case
still answers 200, and must. `*/*` is boilerplate the library wrote, so reading it as consent
to any version reads consent from a default nobody chose. `text/html` on a JSON route is
neither: a type that route cannot answer with cannot be the alternative that makes the request
serveable. Only the first waives.

A wildcard alone is unaffected and still gets the default — it stops *suppressing* an
unsupported version, it does not become one. Which also makes ordering irrelevant, as the
negotiator's docblock already argued it should be: before this, `*/*, …v1+json` and
`…v1+json, */*` both answered 200, but only the second had looked at the version at all.

**Which list decides that is per route, so the listener supplies it and the negotiator holds
none — and it is read from the matched operation, never inferred.** An operation's
`outputFormats` is the list API Platform will itself negotiate against, so asking it is not a
second opinion but the same one, before the fact. `formats` remains the fallback: for our own
controllers, which nothing else negotiates for, and for an operation declaring no formats of
its own. Only the documentation is left open, being the one route that both negotiates its own
format and refuses what it cannot serve.

**Deferring is only safe where something downstream actually refuses**, and two routes look as
though they qualify without doing so. `ContentNegotiationProvider` passes
`$throw = !$isErrorOperation`, so an error operation *never* refuses an unacceptable type: it
falls through to the first of its own formats, deliberately, so that an error can always render
something. And `NotExposedAction` throws before negotiating at all. Leaving either question open
meant nothing ever asked it — `image/png` waived an explicitly named unsupported version on
`/.well-known/genid/{id}`. Having a format list of one's own is not the test; refusing is.

Four drafts got the split wrong, each in a way the last did not, which is why the list is now
read rather than derived. The first held `formats` inside `ApiVersionNegotiator` — which runs on
*every* route — so `/docs` refused `v9+json, application/vnd.openapi+json`, a type it serves, as
an unsupported *version*. The second inferred the list from which `_api_*` attributes a route
carried and refused `/errors/{status}` for `application/problem+json` — the path this API's own
`type` URIs point at. The third deferred to the error routes' own negotiation, which provably
never fires, so `image/png` waived an unsupported version there. The fourth read the global
`error_formats` parameter, which is narrower than what the `Error` resource declares on its own
operations, and so refused `text/html`, `application/xml` and `text/xml` there.

Every one was an inference about the route, and each was wrong about a different family. That
is the coupling the paragraphs below and `UnsupportedFormatExceptionListener` warn against,
reappearing one layer up: whatever answers a format question for all routes at once gets some
family wrong.

**A declared format is not necessarily one this deployment can produce**, so the operation's
list is filtered by format key — asking the serializer itself, never a list kept beside it, for
the same reason `ApiFormatNegotiator` reads `api_platform.formats` rather than a copy: a second
list disagrees with reality the first time either changes, silently in both directions. The
`Error` resource declares `jsonld` and `jsonapi`; this project registers an encoder for neither,
having dropped the hypermedia formats deliberately, so taking them at face value waived a named
version and then 500ed on the way out. `html` is the one exception, kept without an encoder
because an error route renders it through Symfony's error renderer.

That fixes the *waiver* only. A client naming no version still reaches the same 500 —
`Accept: application/ld+json` on `/errors/{status}` — unchanged from before, and a separate
problem: API Platform advertises on an operation a format this deployment cannot serialize.

**Both halves are gated on the same flag, and that is load-bearing.** The waiver and the format
negotiation below it were once decided on different signals — one on the route's attributes,
the other on its controller — and `/validation_errors/{id}` fell between them, answering
`unsupported-api-format` where every other route answered `unsupported-api-version` for the
identical header. Both are 406, so nothing branching on `status` would have noticed; this API
tells clients to branch on `type`, which is exactly what diverged.

**The supported media types come from the `api_platform.formats` container parameter**, never a
second copy. The list is decided in `config/packages/api_platform.yaml`; a copy would disagree
with it the first time either was edited, and the API would publish a set of types it does not
serve. Note this is *only* the resource list — `docs_formats` and `error_formats` are separate
parameters, which is exactly why the listener must not apply it to API Platform's own routes.

These two are the only problem types core itself raises, and the only ones documented in
`Ajajaj\Api\Problem` rather than by their module — versioning and representation are the API's
own concern and `Accept` is HTTP's word, so documenting them there names no domain concept and
leaves `ProblemSchema` free of one, which is the property that rule protects.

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

**A total never travels without `totalIsExact`.** The two members appear and vanish together: ask
for no count and neither is published, ask for one and the flag says whether the number is precise
or a lower bound. It is `true` in every response today — `count=estimate` runs a real `COUNT`,
because at this catalogue's size a `reltuples` probe would be less accurate for no gain — and it
ships anyway, because *that* is the cheap moment. Once clients read `total` as a plain number,
telling them it might be a floor is a change of meaning they cannot detect.

A flag beside the number, not an object around it. Elasticsearch's `{value, relation}` is more
honest and makes every client unwrap a total forever, including the exact case where the relation
says nothing; Algolia's `exhaustive` booleans are this shape. Both vendors default to *not* counting
exactly, on pure compute grounds — approximation is normal operation, not a degraded edge case, and
a contract that cannot express it forces the engine to be slow or the API to lie.

**Branch on the flag, never on the mode requested.** `estimate` answers precisely today; a source
reading a capped search-engine count would not. Which is also why the precision is reported by
`ProductSource` rather than inferred by the provider: only the implementation that produced the
number knows how good it is. No published study measures whether exactness affects shoppers at all
(a verified null, searched twice — see [docs/core-code-study.md](docs/core-code-study.md)), so this
is an engineering choice, and the flag is what keeps it from masquerading as a user-facing guarantee.

## Published names: one vocabulary for query parameters and response members

**Query parameters and response members share a single convention — camelCase — and headers
follow HTTP's own.** `?countMode=exact` answers with `"totalIsExact": true`; `Accept-Language`
stays kebab-case because that is what RFC 9110 made of header names.

Nothing in any specification prescribes a casing style for query parameters. RFC 3986 defines
the query as a bare character grammar with no key/value structure at all, and hyphen,
underscore and both letter cases are equally legal and equally free of percent-encoding. So
this is a consistency decision, and only the *unification* part is evidence-backed: Zalando's
guidelines — the one published guide with a fully verified position — mandate one convention
across query parameters and JSON members, the rule's body being nothing but a cross-reference
to its property-naming rule, while giving paths and headers their own. Their own rationale
concedes no industry standard exists.

camelCase rather than snake_case is forced here rather than chosen: response member names are
derived from PHP constructor parameters by reflection, so they are camelCase by construction.
Picking snake_case for parameters would mean maintaining a second convention the serializer
fights, for a preference no source can justify.

**An unknown parameter name is refused, in every mode.** Unknown *values* were already
refused; unknown *names* were silently ignored, so `?limitt=5` returned the default page size
and `?countmode=exact` a page with no total — both with a 200, both looking like the API had
answered the question. That is the same failure `UnknownCriteriaField` exists to prevent for
filter fields, and casing makes it sharper: names are case-sensitive, so a slip is a
*different valid parameter* rather than an obvious error.

Not debug-only, for the reason debug is additive everywhere else: a request that 400s in dev
and 200s in production means developing against one contract and deploying another.

Each endpoint publishes its own accepted set in `expected.allowed`, so a client correcting a
typo is not offered names another endpoint takes. **That set is the union of what every
module declared** — a module implements `DeclaresQueryParameters`, `_instanceof` tags it, and
`QueryParameterRegistry` answers both providers with the union for that operation. The same
shape as `DocumentsProblemType` and `DeclaresCodeSequences`, and additive, so a module adding
one breaks nothing.

It replaced a constant on each provider. That constant was complete *by construction* —
`PipelineContext` carries criteria, locale and currency, so a hook cannot read the request at
all — and the pipeline exists to make that false: a Resolve-stage hook narrowing the catalogue
for a customer group is the documented use case, and it met an allow-list it could not reach
from outside `Ajajaj\Catalogue`.

**One declaration, three effects**, which is the property worth protecting: the name enters
the accepted set, the published OpenAPI operation, and what its module may read back. The
accepted names and the `parameters:` list inside `#[ApiResource]` were previously two
hand-kept copies that agreed only because one person edited both — and they fail in opposite
directions, one refusing a parameter before it can be read, the other accepting one nothing
documents. **The catalogue declares through the same interface a plugin would**, rather than
keeping its constants and offering declaration only to everyone else: a mechanism core exempts
itself from is one nobody exercises.

Two consequences that are easy to get wrong. **The OpenAPI half must be a factory decorator**,
never the attribute — attribute arguments must be constant expressions, so a set collected
from tagged services cannot be written into `#[ApiResource]` at all, the same constraint that
makes `ProblemSchemaOpenApiFactory` a decorator. And **a declaration names its operation**,
because the same name means different things per route and most mean nothing on more than one:
`limit` on a single product would send a client correcting a typo towards a name that endpoint
also refuses.

**A collision fails the container build, not the request.** Two modules declaring one name on
one operation throws from `QueryParameterRegistryPass` at compile time. Resolved by renaming,
deliberately rather than by precedence: last-wins would make a parameter's meaning depend on
service registration order, and first-wins would ignore a plugin's declaration while still
accepting the name, so the plugin's own reads would return another module's value. Both turn a
visible build failure into a wrong answer at runtime.

A wildcard prefix was considered and refused: an API that accepts input it cannot describe has
stopped being able to publish its own contract. The union keeps that closed — a name nobody
declared is still refused, which is the property that made refusing unknown names worth doing.

**Headers are outside this mechanism.** `Accept-Language` is negotiated, not declared, and
stays written by hand on the operation; a plugin wanting a header has the same problem and
does not yet have this answer.

**Where a declared value arrives is not settled**, deliberately. Today a declaration makes a
name acceptable and documented; reading it back needs either a map on `PipelineContext` —
which widens the one object every hook touches — or a narrow accessor returning only what the
asking module declared, so one plugin cannot read another's input. The second is more work and
keeps the seam honest. Settle it against a real consumer rather than in the abstract.

**Name a parameter for what it takes, not for what it concerns.** `?count=exact` read as
though `count` wanted a number — it is the shape most APIs give it. The mode is the value, so
`countMode` is the name, matching `CountMode` and `Criteria::countMode()` internally. Query
parameter names are case-sensitive per RFC 3986 (unlike headers), so a casing slip yields a
*different valid parameter* rather than an obvious error — one more reason the convention has
to be uniform rather than remembered per endpoint.

## Errors: RFC 9457, a problem plus its `metadata`

Every error is a problem details body. Four standard members, plus **`metadata`** carrying
whatever that problem type publishes:

```json
{
  "type": "/errors/unknown-sort-field",
  "title": "Unknown sort field",
  "status": 400,
  "detail": "Cannot sort products by \"price\". Available: code, createdAt.",
  "metadata": {
    "given": { "parameter": "sort", "value": "price" },
    "expected": { "allowed": ["code", "createdAt"] }
  }
}
```

**`metadata` names its two halves.** `given` is where the offending input came from and what
it was; `expected` is what would have been accepted. Flat, a reader had to know each member
name to know its role — `parameter`, `value`, `allowed` and `minimum` sat side by side saying
nothing about which described the request and which the rule. The location key inside `given`
names its *kind* — `parameter`, `header`, later `pointer` for a request body field — so a
client can tell a query parameter from a body field without guessing, which is the same
distinction the research found every vendor blurs. Data that is neither input nor rule — a
product's `code`, which identifies what was looked for rather than a value that failed —
stays outside both halves.

**`type` is the contract; `detail` is prose.** A client branches on the type URI and never
string-matches the message, which is free to be reworded. Exceptions describe themselves by
implementing `ProvidesApiProblem` — not a central mapping table, which goes stale the first
time someone adds an exception and forgets the entry.

**Domain data goes in `metadata`, never at the top level.** RFC 9457's own examples put
extensions beside `status` (`balance`, `accounts`), and we deliberately do not: a product's
`code` sitting next to an HTTP `status` reads as a response code. Nesting also makes
collision with a standard member impossible by construction.

**Qualify an ambiguous name by nesting an object, not by decorating the name.** A bare `code`
is ambiguous, so it becomes `product: { code: "9999" }` — not `productCode`, and not
`product.code` as a flat key. Three reasons, in order of weight: a real object gives a path
that works in every client (`metadata.product.code`), while a dotted key is
bracket-access-only forever and *looks* like a nesting that is not there; `metadata` already
contains genuine objects (`given`, `expected`), so a punctuated key sits among them saying
the same thing in a different language; and RFC 9457 §4 asks extension names to comprise only
ALPHA, DIGIT and `_`, *"so that it can be serialized in formats other than JSON"* — a dot is
outside that set, and the reason it gives applies wherever the name lives; the published
schema carries that rule as `propertyNames`. A prefix (`productCode`) is merely the weakest
of the three: correct, but it spells out a relationship the structure could express.

**`errors` carries several distinct failures, and nothing else.** RFC 9457 defines it as
*"an array that describes the details of each validation error"*, so it appears only when a
request genuinely failed in more than one place — `?limit=5000&count=maybe` reports both.
Each member is a **whole problem**: its own `type`, `title`, `status`, `detail` and
`metadata`, read exactly as a single-error body is read, with no reduced variant to learn.

This is why `expected` never needs a multi-parameter form, and the answer to the obvious
alternative — keying `given`/`expected` by parameter name inside one problem. That shape
fails three ways: it makes the client join two maps to learn one fact; it has nowhere to put
a failure with no parameter (a header, a body pointer); and decisively, the envelope's `type`
identifies *the* problem, so two parameters failing for different reasons could only ever be
named by one of them. Plurality belongs one level up, where the RFC already put it.

**A single failure is never wrapped.** One problem stays one problem, or every client unwraps
a one-element array forever for the common case. The multi-failure envelope's own type is
deliberately generic — `invalid-request`, meaning "read `errors`" — and its `metadata` is
empty, since duplicating any member's circumstances there would invite branching on the
envelope and missing the rest.

`ProblemMetadata` is built through `forParameter()` / `forHeader()` rather than by hand, so a
producer cannot invent a third spelling of the same location kind.

**Core documents the vocabulary; a module documents its own problem types.** `ProblemSchema`
describes the envelope and `given`/`expected` — the members every problem type uses
identically — and nothing else. It must never name a domain concept: `product` in a core file
is the catalogue's word in the wrong module, it would be a central list going stale the first
time an exception is added without an entry, and since that same definition documents the
envelope *and* every member of `errors`, it would tell a client that a bad `limit` may carry
a product.

A module implements `DocumentsProblemType` next to the exception it describes; the interface
is the whole registration (`_instanceof` tags it), and the factory publishes each as its own
component — `product-not-found` → `ProblemProductNotFound`, an `allOf` of the base schema
plus its own `metadata` members.

What keeps that honest for a client is the base schema saying openness is **expected and
bounded**: `additionalProperties: true` (RFC 9457 §3.2's MUST-ignore rule, in schema) plus
`propertyNames` carrying §4's naming rule. Note that `league/openapi-psr7-validator` ignores
`propertyNames` — verified, not assumed — so the contract test does not enforce it; it is
asserted directly instead.

Responses still reference the generic `Problem`. Pointing each operation at its specific type
needs a per-operation declaration of what it can throw, which is not derivable and is not
worth inventing for one type.

`given.parameter` follows the SmartBear problems-registry convention. The RFC itself defines
only `pointer`, a JSON Pointer into a request body — wrong for query parameters, and the
reason the two live under different keys rather than one overloaded member: a client must
never have to guess which addressing scheme it received. When the write API validates request
bodies, `given.pointer` is that member.

**`type` is a relative reference, and deployment-independent.** It was built from a
configurable base URL, which gave one error kind a different identifier per environment —
and RFC 9457 §3.1.1 makes a changed type URI a *new problem type*, so stage and production
were publishing what a client had to read as two unrelated errors. `/errors/<slug>` is the
whole value, identical everywhere. The RFC permits it: `type` is a URI **reference**, and
§3.1.1 tells consumers not to dereference it automatically, so it need not resolve. If
per-deployment documentation is ever wanted, it belongs in a member of its own — the
`doc_url`/`more_info` split Stripe and Twilio use, keeping a stable identifier apart from a
movable link.

**Debug is production plus members — never minus one, never altered.** The `exception` block
(class and source line) is debug-only and purely additive, so one published schema describes
both builds and a body valid in one environment is valid in the other. `metadata` is always
present, `{}` when the problem has no circumstances to report, so nobody has to wonder
whether a build stripped it.

`detail` is the single member that differs, and only because RFC 9457 defines it as prose
consumers must not parse: a 5xx outside debug is reduced to a generic line, since an
unexpected exception's message can carry a DSN with credentials. That reduction is the point
— it is why the rule is stated about members a client *branches on* rather than about bytes.
All of it is tested, including the additive rule itself — see `tests/Api/`.

## One clock, and the instant travels

**Every instant originates from `Psr\Clock\ClockInterface`.** Never `new DateTimeImmutable()`,
`time()`, `date()`, `NOW()`, `CURRENT_TIMESTAMP` or a driver's `now()` helper. `symfony/clock`
provides the implementation and `MockClock`; the interface is autowired.

**A query receives the instant as a bound parameter, never as SQL.** This is the part that is
easy to get wrong, because the surveyed cores all do it the other way — Medusa emits
`knex.fn.now()`, Spree compares against `Time.current` inside a scope. Evaluating a validity
window *at read time* is right (see the filtering rule below); letting the **database** decide
*which instant* is not:

```php
$now = $this->clock->now();
$queryBuilder
    ->andWhere('pricing.startsAt IS NULL OR pricing.startsAt <= :now')
    ->setParameter('now', $now);
```

Three reasons, in increasing weight. A `MockClock` cannot reach into the database, so a test
that freezes time cannot assert anything about `NOW()`. `PriceContext` already carries an `at`
member for a preview of tomorrow's promotion or a backdated invoice — `NOW()` silently
overrides it, making that member a lie. And under worker mode with several FrankenPHP
containers, two queries in one request can observe two different `NOW()` values from two
database sessions; the instant has to be decided once, in PHP, and carried.

**Entities take their creation time as a required constructor argument.** An entity is not
DI-managed and cannot hold the clock — but it does not need to, because an instant is a value
and passing a value couples nothing. Required rather than defaulted, since a nullable default
means a forgotten argument silently falls back to wall-clock time and the seam applies only
where someone remembered it. `ProductFactory` is where the clock enters the catalogue.

The payoff is that `createdAt` becomes assertable. It is a published sort field, and ordering
by it cannot be tested at all when every row is stamped with whenever the suite happened to
run. Tests use `Ajajaj\Tests\FixedClock` for a stable instant, or `MockClock` when they need
to move time.

## Filtering is on resolved values, never on stored ones

**A source may filter and sort only on values a resolver produced.** `variant.price.amount` is
an input to `PriceResolver`, and `variant.available` an input to `AvailabilityResolver` —
neither is the answer. A `WHERE` against either is correct only for as long as the P0
implementation happens to be a passthrough, and wrong silently afterwards: the listing would
filter on the stored number while the product page renders the resolved one, so a catalogue
filtered to "under 500" shows products priced at 700 for that customer group.

The consequence is that resolved values must be **materialised** for whatever engine filters —
written from the resolver's answer, not copied from the column — and kept current when their
inputs change. That invalidation is the real cost, and it is why "just add a column to
`FILTERABLE`" is never the answer for a resolved field.

**The mechanism is a projector, and it is [docs/projection.md](docs/projection.md).** A
resolver produces a value, a `Projector` walks and writes, a `ProjectionWriter` stores it for
the engine that filters. What must *not* happen is the tempting shortcut of having the
resolver hand the source something queryable — a fragment, a criteria object, a "connector" —
which is the same leak as Sylius's `createListQueryBuilder(): QueryBuilder` one layer down: a
plugin pricing from a supplier API can produce a *value* and can never produce a `WHERE`
clause.

Four consequences of that document worth knowing without reading it:

- **A projection is fed, not shared.** Storage belongs to whatever filters, so an OpenSearch
  source is handed documents rather than made to read PostgreSQL. Only the value plus its
  coordinates crosses the seam.
- **A validity window is carried on the row and evaluated in the read predicate**, never
  projected away. So nothing re-runs because time passed — the reverse of the obvious design,
  and the survey's most useful result. The instant is bound as a parameter, per the clock rule
  above.
- **The staleness contract**: a stale projection may return the wrong set and the wrong order;
  it may never be the origin of a number a client sees. Identifiers alone do not buy that —
  an aggregation over a projected field is a displayed value too.
- **A batch resolver must answer every subject it is handed; only a coordinate may be
  absent.** `resolveAcross()` varies the *context*, so a missing key means "no price in this
  currency" — a real coordinate with no row, which is what makes a filter exclude an unpriced
  variant rather than match it at zero. `resolveMany()` varies the *subject* at one fixed
  context, so a missing key names nothing and is indistinguishable from a dropped variant.
  Both consumers refuse a short result by name rather than reading a property on null.

`Criteria::filterByResolved()` is the vocabulary, deliberately separate from `filterBy()`: a
resolved value is only meaningful at a *coordinate* (a price is per currency), and a stored
fact has nowhere to put one.

**Which engine filters is deliberately not assumed.** `ProductSource::matching()` returns
identifiers and mentions no Doctrine type precisely so an implementation can be OpenSearch,
Redis or a hosted search service ([docs/data-sources.md](docs/data-sources.md)). A design that
reaches the resolved value through a DQL join satisfies today's implementation and quietly
undoes that seam; the materialised shape has to suit any of them. Facet counts point the same
way — disjunctive counts over price bands are what a search engine is good at and SQL is poor
at.

Fields that are genuinely stored facts — `code`, `createdAt` — are filterable directly. The
rule is about fields a resolver owns.

**Price filters carry a range, not a bucket.** The tempting simplification — offer "under
500 Kč / 500–1000 / over 1000" and dodge the range vocabulary entirely — is refused on
evidence, not taste. Baymard's position is that *"users should be able to define their own
price ranges"*, and the incumbent already does: its storefront posts free-form
`priceMin`/`priceMax` and contains no bucket markup at all, while rendering every *other*
filter on the same page as counted checkboxes. It renders discrete options as checkboxes
when it wants them, and deliberately does not for price.

Two consequences for whoever builds this. The bounds are **derived per result set**, not
fixed globally — the incumbent exposes a different min/max per category (face creams,
fragrances and cleansers each span their own range, several-fold apart), so a global ladder would be wrong
almost everywhere. And a slider alone cannot express a boundary: Baymard's testing found
handles *"overly sensitive"* with subjects needing repeated attempts, so a continuous
control must always be accompanied by min/max text inputs. That is a storefront concern, but
it decides the API's shape — the endpoint has to accept an arbitrary pair, so `Criteria`
needs a genuine range vocabulary.

## Writes: merge-patch, and why there is no PUT

**`POST /products` creates, `PATCH /products/{code}` changes, and nothing replaces.** The
reasoning is [docs/write-api.md](docs/write-api.md); what follows is what bites while writing
code.

**PATCH is JSON Merge Patch (RFC 7386), sent as `application/merge-patch+json`.** Its three
states are the ones `docs/priorities.md` had already committed to for imports — an omitted
member preserves, `null` clears, `""` is an ordinary value — so the standard was adopted
rather than a convention invented that would mean the same thing with none of the
recognisability.

**PUT is refused, not merely unbuilt**, and answers 405. Full replacement means an omitted
field unsets the value, which is the *opposite* of the import rule; offering both gives one
product two write paths whose omission semantics disagree, with nothing at the HTTP layer to
make a client notice which it holds. That is the silent-data-loss class the priorities
document convicts WooCommerce of. DELETE is absent for a different reason: what a merchant
means by it is a visibility flag, which does not exist yet, so neither half is offered.

**`deserialize: false` on every write operation, and it is load-bearing.** API Platform would
decode the body into `ProductResource`, whose properties are typed and non-nullable — so
`absent` and `null` become one value before any code runs and the whole contract dies at the
framework boundary, invisibly, with every field still looking right. `MergePatchDocument`
holds the decoded array instead and is asked `names()` / `clears()` before `value()`.

Two consequences that are easy to miss, both found by a failing test rather than by reading:

- **`read: false` too, on PATCH.** API Platform's `ReadProvider` otherwise runs first and
  404s before the processor is reached, because the operation declares no provider — and it
  cannot: applying a patch needs the *entity*, while a provider yields the read DTO, which
  has no setters and is not what gets persisted.
- **The 415 moved with the body.** `DeserializeListener` is where API Platform raises it, and
  `deserialize: false` skips that listener — so plain JSON was accepted on PATCH, which is
  exactly the ambiguity refusing PUT exists to prevent. `JsonMergePatchReader` now takes the
  accepted media types per operation and refuses the rest.

**`{}` and `[]` decode to the same empty PHP array**, so every "is this a JSON object?"
check has to allow `$decoded === []` explicitly or it refuses an empty patch — which is what
a client sends whenever the diff it generated was empty. The idiom appears three times, in
`JsonMergePatchReader` and twice in `ProductWrite`; it is stated at each rather than
extracted, because the reason differs slightly per site and a shared helper would hide which
one is being asked.

**A numeric-looking string stops being a string once it is an array key.** PHP coerces
`'1'` to `int` there, so carrying a client-supplied key through an array turned a locale into
an integer and `Product::translate(string $locale, …)` threw a TypeError under `strict_types`
— a 500 for a request that deserved a 422, and only on the path that used an array key, so
the create endpoint crashed where the patch endpoint answered 200. The fix is to validate the
*shape* of such a key before it is used as one; a BCP 47 tag starts with a letter, so
requiring that removes the whole class rather than the symptom. Worth remembering wherever a
key comes from JSON: `array_map(strval(...), array_keys(...))` does not survive a round trip
back into an array.

**A write must never answer success for something it did not do.** Four bugs of that shape
were found by probing the running endpoint rather than by reading the code, and they are the
same mistake in four costumes — see [docs/write-api.md](docs/write-api.md). The rule they
yield: when a loop over client input can legitimately run zero times, ask separately whether
the input *could* have named anything, because "you asked for nothing" and "what you sent
could not be read" are different answers and only one of them is honest.

**`validate: false` as well, and not because validation is unwanted.** API Platform's
`ValidateListener` publishes a `ConstraintViolationList` body, which is not RFC 9457 and does
not match the published Problem schema. The writer validates the **entity** — where the
constraints already live, next to the columns they describe — and renders violations as
`errors` with `given.pointer`, so this API has one error shape rather than two.

**Validation failures are 422 and address the body by JSON Pointer.** `translations[cs].slug`
becomes `/translations/cs/slug` through `ViolationPointer`, in one place, so a member never
gets two spellings. 400 stays for a body that could not be *read* — absent, not JSON, or JSON
that is not an object — because the client's remedy differs. Several failing fields are
several problems in `errors`; one failure stays one problem, the same rule
`criteriaFrom()` applies to query parameters.

**The OpenAPI problem decorator covers every method, not just GET.** It was GET-only for as
long as the API was read-only, and a write operation inherits API Platform's stock `Error`
and `ConstraintViolation` schemas unless something replaces them — so `POST /products`
published a 422 shaped like a ConstraintViolationList while returning a problem. Nothing
failed; the documentation was simply wrong, which is worse than missing, because a generated
client trusts it. `ApiMatchesDocumentationTest` now validates real write responses too.

**What a write may not do**, each refused rather than ignored so a client is never told 200
for something that did not happen: change `code` (it is the address the resource answers at),
send `currency` without `price` (it would reinterpret the existing amount in another
currency), or name a member the resource does not have.

**When variants get their own endpoint, `PATCH /variants/{sku}` must carry no `stock`
member.** Stock is a ledger, so "set stock to 5" is a POST of an entry, not an update of a
number — and a PATCH field would let a warehouse adjustment and an order-driven change travel
different paths, which is the corruption the ledger exists to prevent. Nothing enforces this
yet except the note here and in the document.

**Auth: these endpoints require `catalogue.product:write`.** See the authorization section
below. Reads stayed public, deliberately.

## Idempotency: a key claimed atomically, and a stored answer replayed

**`POST /products` honours `Idempotency-Key`**, so a client that times out and retries gets
one product rather than two. [docs/write-api.md](docs/write-api.md) carries the reasoning;
this is what bites while writing code.

**The reservation is `SET NX`, and that is the whole mechanism.** Deduplication is a race
before it is a repeat: two identical requests arriving together both find nothing stored, so
a read-then-write store lets both create. One atomic step both claims the key and reports what
already holds it. This is also why the store is not a `CacheInterface` pool — `get()` computes
on a miss, which is exactly the read-then-write shape with the window still in it.

**Three answers, and the two refusals mean different things.** A finished repeat replays the
stored response with its original status; an in-flight one answers `423 Locked`; the same key
on a *different* request answers `409 Conflict`. `423` invites the identical request again
shortly, `409` says retrying unchanged will never work — a client that cannot tell them apart
either gives up on a request about to succeed, or retries one that cannot.

**A `2xx` and a `4xx` are stored; a `5xx` and a `3xx` are not.** A refusal on the merits will
be repeated identically, so replaying it is honest. A `5xx` is the server's fault and a retry
should genuinely retry — storing one would make a transient failure permanent for the whole
retention window. A `3xx` points somewhere that can stop being true, so the rule is written as
*what is replayable* rather than as "not a 5xx": the two differ only for a redirect, and
silently.

**Reservations expire in five minutes; stored answers last the full window.** A request that
dies before `kernel.response` never releases its key, so a full-window reservation would answer
`423` to every retry for a day — the lockout releasing exists to prevent, reached by the one
route that skips it.

**`complete()` and `release()` are compare-and-swap on the fingerprint, run as one Lua script.**
A lapsed reservation plus eviction means a stalled request can finish after another has claimed
the key and answered; a blind write would hand the second client a response naming a product it
never created, and a blind delete would allow a third create. A read-then-write in PHP would
reintroduce the window `SET NX` exists to close.

**The store being unreachable is a `503` for a keyed request and nothing at all for any
other.** A cache that is down is skipped because its absence costs only time; this store is
what stops a retry creating a second product, so proceeding without it drops the guarantee
silently — precisely when retries are most likely.

**The connection is resolved through a service locator, and that is load-bearing.**
`RedisAdapter::createConnection()` connects while it constructs, so an injected `\Redis` made
an unreachable Valkey fatal for *every* request reaching the listener — a keyless
`POST /products` answered 500 with the connection string in `detail`. A locator defers it to
the first call that needs it. `lazy: true` alone is not enough: resolving a lazy proxy still
constructs it, so the deferral has to be the *lookup*.

**The key is capped at 255 printable ASCII characters and refused otherwise.** It is
client-supplied, becomes a store key and is echoed into two problem bodies. Refused rather than
truncated: shortening merges two keys a client meant to keep apart, and then calls its second
request a duplicate of its first.

**It runs below the firewall and below authorization, at a hand-written priority of 4.** Both
halves matter. Claiming a key before authentication would let an anonymous caller lock an
arbitrary key for the retention window and answer `423` to its rightful holder — a denial of
service costing one request. And the priority is written by hand for the same structural reason
`PermissionListener`'s is: `OrderedListenerPass` emits one contiguous block per event bounded by
the tightest anchor any member names, so anchoring this below the firewall would drag
`ContentNegotiationListener` from 30 to under 8 — a listener whose own constraint is
`after: router`. Two listeners wanting opposite sides of one anchor is a shape a single block
cannot hold, and this is the second such case rather than a new kind of exception.

**Which operations accept a key is declared on the operation** (`AcceptsIdempotencyKey::KEY` in
`extraProperties`), never inferred from the method. `POST` is today's case, but merge-patch is
idempotent by construction, so `PATCH` needs no key until one computes a value from the current
one — a `+10%` bulk price change would. An operation declaring nothing ignores the header, so no
endpoint starts refusing requests because a client sent one it does not know about.

**The state lives on the request, never on the service.** The kernel is resident under worker
mode, so a key held on the listener between `kernel.request` and `kernel.response` is the *next*
request's key — and the failure is silent, storing one request's answer under another's.

**A replay draws no code from the sequence.** `nextval` is deliberately never rolled back, which
is what made a refused create burn a code per attempt until validation moved before construction.
Idempotency must not reintroduce that from the other side: answering from the store
short-circuits the kernel, so nothing downstream runs at all.

**The fingerprint is method, path, media type and body — and deliberately not the credential.**
`Content-Type` is in it because this API makes it carry meaning, so identical bytes under two
types are two requests. The credential is out of it because a key is claimed after
authorization, so two accounts cannot race for one without one already being refused, and
folding the token in would make a client that rotated its credential mid-retry create a second
product.

**A test must not recompute the fingerprint.** Two did, and the day the media type joined the
hash they kept agreeing with the old rule — reporting a reused key where the code correctly
reported one in flight, wrong while looking right. `IdempotencyListener::fingerprintFor()` is
public so a test asks rather than reimplements.

**The storage is replaceable, and one test proves it by replacing it.** `IdempotencyStore` is
four primitive-typed methods with no Redis vocabulary anywhere in the abstraction, so a table or
a hosted key-value service is an alias repoint — the same shape as `ProductSource`. The store's
own settings sit in their own config file, so a deployment that swaps it does not inherit a
Valkey URL it never uses. The one requirement the signatures cannot carry is stated on
`reserve()`: a reservation must expire far sooner than a stored answer, or a request that dies
without releasing locks out every retry for the retention window.

**Tests use the real Valkey, not a double**, because the property worth testing is atomicity and
an array-backed fake implements the very race the store exists to avoid — it would pass hardest
where the code is most likely to be wrong. The cost is that Valkey sits outside DAMA's
transaction, so `tests/Api/IdempotencyTest.php` releases its own keys in `tearDown()` and
generates a fresh key per test; a fixed one would make the second run replay the first run's
answer and pass for the wrong reason.

## Permissions: a generated vocabulary, declared by the module that owns it

**A permission is `module.resource:operation`** — `catalogue.product:write` — and the set of
them is the union of what every module declared. [docs/auth.md](docs/auth.md) argues the
model from a survey of seven cores; this is what the code does with it.

**Generated from resource × verb, never hand-written per resource.** `CrudPermissions::for()`
produces all of a resource's permissions at once, so `read`, `write` and `delete` cannot drift
apart in spelling, and a verb added later reaches every resource without anyone revisiting
them one by one. Vendure shows the cost of the alternative: it has both `ReadCatalog` and
`ReadProduct`, so every resolver must remember to accept either, and forgetting one silently
over- or under-restricts.

**`Permission` is a class, not an enum, and that is forced rather than preferred.** An enum's
cases must be literals, so a *generated* vocabulary cannot be one. The cost is that
permissions are not singletons and `===` is meaningless on them; `equals()` and `satisfies()`
are the vocabulary, and neither invites the comparison that would silently be wrong.

**Wildcards are ordinary permissions with no branch in the checker.** `*:*` is super-admin,
`catalogue.product:*` everything to products, `*:read` a reporting account — each satisfying a
requirement because its components match, not because it is special-cased. Medusa's shape, and
the reason to copy it: a "is this the super user" branch is a second place the rule lives, and
two places drift. Here a wildcard is a row a merchant can grant, revoke and read like any other.

**Satisfaction is asymmetric, and this is the half worth getting right.** `$held->satisfies($required)`
lets a wildcard *held* widen what its holder may do, and never lets a narrow permission answer
a wildcard *requirement* — otherwise `catalogue.product:read` would satisfy a demand to do
everything. Written in that order so the direction reads out of the call site.

**A module declares its own permissions**, through `DeclaresPermissions`, and implementing the
interface is the whole registration — `_instanceof` tags it. The same shape as
`DeclaresQueryParameters`, `DocumentsProblemType` and `DeclaresCodeSequences`, and the failure
it prevents is the sharpest of the four: an untagged declaration leaves every name it meant to
publish undeclared, so an endpoint requiring one refuses it as unknown, and the investigation
goes to the endpoint rather than to the missing tag.

**The catalogue declares through that same interface** rather than core keeping constants and
offering declaration only to plugins. A mechanism core exempts itself from is one nobody
exercises — the day a plugin's declaration stopped reaching the vocabulary, nothing in core
would have been using the path that broke.

**Two modules claiming one name fail the container build**, from `PermissionVocabularyPass`, not
the request. Resolved by renaming, deliberately: last-wins would make a permission's meaning
depend on service registration order, and first-wins would ignore a plugin's declaration while
still accepting the name — so the plugin's own checks would pass against another module's
permission. Both turn a visible build failure into a wrong answer at runtime, and here a wrong
answer is an authorization decision. The `module.` prefix is what keeps genuine collisions
rare enough for refusal to be reasonable.

The pass mirrors `QueryParameterRegistryPass` branch for branch, including that **every guard
throws rather than skipping**: a tagged service this pass cannot construct must fail the build,
because skipping it drops it from the collision check while leaving it tagged and live — the
duplicate then reaches runtime, which is what the pass exists to prevent, arrived at silently.

**Collisions are detected by instance, not by class name.** Two anonymous classes from one
`new class` expression share a class name, so comparing names would let a real collision
between two such declarations pass. Identity answers the question actually being asked — did
this name come from somewhere else? — while still letting one module name a permission twice,
which is one claim made twice rather than two modules disagreeing.

**The vocabulary is closed.** A wildcard *prefix* — "this plugin may declare anything under
`wishlist.`" — was considered and refused: a vocabulary that accepts names it cannot enumerate
has stopped being able to publish itself, and publishing it is the point, since a permission is
a contract with whoever grants it. It is also never validated against what anything *requires*:
a vocabulary that shrank must not make an existing role unloadable, because roles are rows
written by people, and removing a plugin should fail to satisfy its permissions rather than
fail to read the roles that mention them.

**Nothing enforces any of this yet.** The vocabulary is the published half; the voter, the
attribute and the entities are the sub-issues that follow, and until they land the write
endpoints are still open.

## Authorization: an endpoint names a permission, and the answer is a row

**`POST /products` and `PATCH /products/{code}` require `catalogue.product:write`.** Reads —
`GET /products`, `GET /products/{code}`, `/docs.json`, `/health` — require nothing, and that
absence is the decision rather than an oversight: a storefront's listing is anonymous by
definition, so requiring a credential there would mean shipping one into a browser. It is also
the trap the availability filter already refuses by defaulting to no filter — a default that
hides rows from whoever did not authenticate is invisible to every export and integration that
never thinks to ask.

**The requirement travels on the operation, in `extraProperties`.** `#[ApiResource]` takes
`Post`/`Patch` instances in `operations:`, so there is nowhere to attach another attribute;
`RequiresPermission::KEY` is the key, the same shape as `UnversionedRoute::DEFAULT` and for the
same reason — the claim sits on the thing it describes and cannot outlive a rename.

**API Platform's own `security:` argument is deliberately unused.** It evaluates an
ExpressionLanguage string at runtime: the same stringly-typed policy one layer down, and the
one that cannot be checked before deploy. The local counter-example is a booking application's
hundreds of hand-written `security:` expressions, most of them `is_granted('ROLE_ADMIN')` in two
quote styles, plus a `NO_ONE` pseudo-role because "nobody" cannot be said declaratively.

**`PermissionListener` resolves the operation itself, from `_api_resource_class` and
`_api_operation_name`.** Reading the `_api_operation` request attribute is the obvious way and
is wrong: API Platform sets it inside its controller, long after `kernel.request`, so a
listener reading it sees `null` on every request and silently authorizes nothing — while every
endpoint answers exactly as it did before, which is what makes the failure invisible. Found by
probing a real request, not by reading.

Authorizing at `kernel.request` rather than in the processor is also what stops an
unauthenticated caller mapping the write contract: a refused request must not first have its
body deserialized and validated, or the 422 it gets back teaches it which fields exist.

**401 and 403 are different answers to different questions.** A 401 says sending a credential
might help; a 403 says retrying with *this* credential never will. So an anonymous request to a
protected endpoint gets 401 and an under-privileged one gets 403, each as an RFC 9457 problem
documented by the module that raises it — `authentication-required` by Identity,
`permission-denied` by Authorization. `ProblemSchema` learns neither, because it also describes
every member of `errors`.

**The firewall is `lazy`, and `/health` is `security: false`.** Both are load-bearing and both
were found by probing. Without `lazy`, the firewall authenticates every request, so an
anonymous `GET /products` is refused by the entry point before reaching an operation that
required nothing — the public catalogue answers 401. And `security: false` on `/health` differs
from `access_control: PUBLIC_ACCESS` in the case that matters: under `PUBLIC_ACCESS` the
authenticator still runs, so a probe sending a malformed `Authorization` header would be
refused and the container marked unhealthy. A test asserts exactly that case, because nothing
else distinguishes the two configurations.

**`ApiTokenAuthenticator::supports()` returns `false`, never `null`.** Symfony reads `null` as
*lazy* — "authenticate when someone asks who the user is" — not as "no opinion", so returning
it runs the authenticator on every anonymous read and 401s the catalogue. Verified against
`AuthenticatorManager::supports()`, which folds `null` into a `$lazy` flag rather than skipping
the authenticator.

**Tokens are opaque bearer tokens, and only their SHA-256 is stored.** The table must not be a
list of working credentials — a dump or a read-only replica would otherwise hand over every
account. Not a password hash, deliberately: the token is 32 bytes from the CSPRNG, so there is
nothing to guess and a work factor would only slow every authenticated request, while a
per-token salt would turn an index lookup into a table scan. The `ajajaj_` prefix is what makes
a leaked token recognisable to a secret scanner.

The shape is `Authorization: Bearer …` precisely so JWTs can replace the implementation without
a client, a test or a `vary` header changing.

**The first administrator is `ajajaj:admin:create`; the `super-admin` role is a `basic-data`
migration.** That split is the code/data line applied to bootstrapping: a role is data every
environment needs identically, a credential is a secret that must not live in a file. A
migration would bake one password hash into a history `ajajaj:migrations:reset` replays on every
developer machine and every CI run, and cannot prompt for a better one; a fixture cannot do it
at all, since `DoctrineFixturesBundle` is registered for dev and test only. It fails closed — a
fresh production database serves 401 on every write until someone runs the command.

**A `basic-data` migration must be timestamped after the structures it depends on.** Nextras
orders every migration by *filename* across all groups, using the group dependency only to
break ties between identical names (`Engine\OrderResolver::sortFiles`). A basic-data file
timestamped before the table it fills runs first and dies on `relation "role" does not exist`.

**Nothing caches the flattened permission set yet.** `TokenStorageViewerResolver` walks the
role assignments per request, deliberately: under worker mode a set cached on a resident
service is the next request's identity, answered with the previous request's entitlements and
raising no error. The per-session cache is a separate change with its own store.

**Negotiation answers before authorization, and the firewall sits between them.** On
`kernel.request`: `ContentNegotiationListener` at 30, Symfony's firewall at 8,
`PermissionListener` at 6. So a write carrying both an unserveable `Accept` and no credential
answers **406, not 401** — a version this API does not implement is unserveable whoever is
asking, and making that refusal wait for a credential would tell an anonymous client to
authenticate before learning the request was never serveable. The 406 discloses nothing the
client did not itself state.

**`PermissionListener` is the one hand-written listener priority in this project**, and the
exception is structural rather than an oversight. It must run *below* the firewall — the token
storage is empty until the firewall has authenticated, so above it every authenticated request
looks anonymous and every write is refused. But `OrderedListenerPass` emits **one contiguous
block per event**, bounded by the tightest anchor any member names, so declaring
`after: firewall` drags `ContentNegotiationListener` down with it — from 30 to under 8, moving
a listener whose own constraint is `after: router` and whose whole point is answering before
anything else can. The two want opposite sides of one anchor, which a single block cannot hold.

What keeps the number honest is `ListenerAnchor::Firewall`, asserted against the running
dispatcher, plus a test pinning both bounds — authorization below the firewall, negotiation
above it. A plugin adding a `kernel.request` listener that reads the viewer inherits the same
constraint and should say so the same way.

## Locale: negotiated against the table, and spelled the way it is stored

**A request's locale is `RequestedLocale`, never `getPreferredLanguage()` called bare.** Three
endpoints each spelled the negotiation themselves and all three were wrong the same way, which
is the argument for the seam rather than a helper: a deployment reading its locales from
somewhere else re-points one service and the call sites do not change.

**The served-locale list is what the tag is matched against.** Taken raw, `Accept-Language` is
echoed back whatever the client wrote, so a tag naming no locale this shop serves became a
locale in its own right — `pl-PL` matched no `locale` row and no translation, and fell to the
shop default *past the Polish text it had asked for*. `Accept-Language` is a list of
alternatives, so a client sending `pl-PL,pl;q=0.9` has said in so many words that plain Polish
will do, and was answered in Czech anyway. The list also settles `*`, which RFC 9110 §12.5.4
defines as **no** preference: as a literal locale it made every such response disclose a
fallback from a language nobody had requested.

**Matching alone is not enough — the separator has to be put back.** Symfony canonicalises a
negotiated tag to its own internal spelling, which uses an underscore, and it does so whatever
the supported list is spelled like; verified, not assumed. Locales are stored hyphenated,
because BCP 47 uses a hyphen and so do `Accept-Language` and `Content-Language`. So the hyphen
is the published form and the underscore is an implementation detail that must not escape into
the model — `str_replace` on the way out, rather than storing locales underscored.

The two halves fail differently and both must hold. Without the list, a regional tag reaches
nothing; without the `str_replace`, a **served** regional locale reaches nothing — `de-AT` is
the case, and it ships in `LocaleFixtures` precisely so the parent chain is visible in
development, which is exactly what was unreachable.

**`Request::getPreferredLanguage($served)` is not the mechanism, and this is the trap worth
recording.** It looks like the whole answer and is the obvious way to write this. Two things
make it wrong, both verified against Symfony 7.4's source rather than inferred:

- **It never reports a miss.** Both its exits are `return $locales[0]`, so an unmatched request
  is answered with whatever row `findAll()` returned first — an order PostgreSQL does not
  promise. A re-seed, a restore or a shop whose default is simply not the oldest row then
  serves the entire anonymous catalogue in another language, as a well-formed 200. The first
  version of this passed its own wildcard and unknown-tag tests purely because `cs` happened to
  be row one; the fixtures now put the default deliberately *not* first, so that coincidence
  cannot pass again.
- **It matches with `str_starts_with($served, $combination)`**, which is directional: a served
  `de-AT` matches a client asking for plain `de`, handing Austrian text to a German client and
  skipping the `de-AT → de → default` hop the chain exists to make deliberately.

So the tag is narrowed to its base language here, longest form first, and a miss is a miss —
the shop default is a decision, not a table row. Every fixture that seeds locales now persists
the default **last**, so a reintroduction of first-row-fallback cannot pass the tests by
coincidence the way the first version of this did.

**`q=0` is skipped rather than ranked last**, the same reading `Accept` already gets, since
`getLanguages()` keeps such an entry in its list and would otherwise answer in the one language
the client refused. The rejected tags have to be read back *through* `getLanguages()` rather
than off the raw header, because Symfony canonicalises on the way through and a comparison
against the raw spelling misses whatever it rewrote — `de_AT;q=0` arrives as `de-AT`,
`de-AT-1996;q=0` loses its variant subtag, a grandfathered `i-cherokee;q=0` loses its prefix.
Each is a rejection that then matches nothing, so the refused language is served: the failure
the whole check exists to prevent, reached through the check itself.

**A cache key must fold the spellings it accepts, not merely admit them.** Widening
`PipelineCacheKey`'s shaping to take a hyphen made `de-AT`, `de_AT` and `DE-at` three keys for
one response — the multiplication that method exists to bound, caused by the method itself. It
normalises now. Accepting a wider alphabet and normalising are one change, never two.

**One reader of the locale table, shared.** `ServedLocales` owns it, and both the chain walker
and the negotiator ask it. Two caches of one table go stale independently, and a request
negotiated against locales the chain no longer knows resolves past a translation that exists —
the same silent wrong-language 200 the worker-mode reset exists to prevent, arrived at from a
second direction. `reset()` lives there now rather than on the resolver, which holds no state
at all.

## The pipeline knows who is asking, and the cache key says so

**`PipelineContext` takes a required `Viewer`.** That is what makes "a plugin narrows the
catalogue for a customer group at Resolve" writable at all — the motivating example for
Build-stage hooks ([docs/pipeline-hooks.md](docs/pipeline-hooks.md)), which could not be
expressed while a hook had no way to know who was asking.

**Required, never defaulted to anonymous.** Same reasoning as `createdAt` on
`IdentifiableEntity`: a default means a forgotten argument silently produces the anonymous
viewer, so the seam applies only where someone remembered it — and the failure that hides is a
response computed for an admin being served to a visitor.

**The viewer is a value carried through the context, never a service.** Under worker mode a
service that could answer "who is the current user" holds one request's identity into the next
one. `ViewerResolver` builds it once per request; nothing else may be asked.

**`PipelineCacheKey` is published, and nothing consumes it.** There is no response cache —
`docs/determinism-and-activation.md` still lists where one would live as open — so the key
exists as a *contract* whoever builds a cache cannot quietly omit the viewer from. Writing it
alongside the cache would make "does the viewer belong in it?" a detail competing with getting
anything cached at all, and the answer that ships is the convenient one. Three tests fail the
moment the viewer leaves the key. The shape `Idempotency-Key` was in until it was
implemented — which is the point of publishing a contract ahead of its mechanism: the header
started deduplicating without a client changing anything, and a cache key will start being
consumed the same way.

**Anonymous contributes a literal, not an absence.** Varying the key by viewer only when
authenticated is correct exactly as long as no hook varies an anonymous response — and a plugin
narrowing by a geo-IP customer group is what the seam exists to allow. It costs nothing: every
anonymous request shares the literal, so the cache does not fragment. A branch would rot; a
value that happens to be constant today cannot.

**The key includes the permission set, not just the identity.** Two administrators with
different roles may see different catalogues, so keying on the user id alone would serve one
the other's response. It is hashed inside `Viewer::cacheKeyPart()` — a key is not a place to
publish someone's entitlements, and the list is unbounded.

**Components are length-prefixed, not joined by a separator.** A separator makes two different
requests collide the first time any component can contain it: a locale cannot, a filter value
can, and the result is one page of the catalogue silently answering for another. Today's values
happen to be safe, which is exactly why it would go unnoticed until they were not.
`ProjectionCoordinates::canonical()` records the same lesson and solves it by encoding; this
counts, which no value can forge. A test crafts a filter value reproducing the markers a naive
join emits — the first version of that test used a value merely containing a colon, which
collides with nothing and would have passed against the broken encoding.

**Filters are sorted, sorting is not.** Naming filters in another order asks the same question,
so a key that varied would miss almost always while appearing to work; sort order *is* the
answer's order, so two orderings are two responses. Multi-select facet values and resolved
filters are sorted for the first reason — a facet is a set, and a resolved filter's position in
the list is set by which hook appended it, which is a graph the client does not control.

**Every sort in a cache key passes `SORT_STRING`.** PHP's default `SORT_REGULAR` compares
numeric-looking strings *numerically*, so `"1e2"` and `"100"` compare equal and keep their input
order — the sort then normalises nothing and one request produces two keys. It is reachable
from client input: a filter *name* is client-supplied, and PHP has already coerced a numeric one
to an `int` array key by the time it is sorted. Availability's values are non-numeric, which is
exactly why the first version of these tests passed against the broken sort.

**The locale is bounded before it enters the key, twice over.** A request's locale is now
negotiated against the served-locale table (see the section below), so a tag naming nothing this
shop serves arrives as the shop default and can no longer multiply entries — the bound a client
can actually reach. The shaping in `PipelineCacheKey` is the second one, for a context nothing
negotiated: an import, a console command, a plugin resolving a locale of its own. Anything not
shaped like a language tag collapses to one bucket, which is correct rather than merely cheap:
such a request gets the shop's default translation anyway. Currency needs no such guard, because
the provider already refuses one the shop does not price in.

**That shaping accepts both separators, and the hyphen is the one that matters.** A locale
arrives spelled as the table stores it, so accepting only Symfony's underscored canonical form
would pool every *served* regional locale — `de-AT` — into the same bucket as unparseable junk,
serving one Austrian response to a German one. The underscore stays accepted so a context built
straight from a raw negotiation result is not silently pooled either.

**The key is not hashed.** It reads as itself in a cache dump and in a failing test, and
hashing belongs to whatever store arrives, which may have its own length limit. Doing it here
would trade a diagnosis for a checksum before anyone needed one.

## Stock: availability now, quantity later

`Ajajaj\Stock` answers one question — **can this be sold** — through `AvailabilityResolver`,
and deliberately cannot answer "how many". P0 is `FlagAvailabilityResolver`, reading a
merchant-set `available` boolean on the variant. That is parity with the incumbent, whose
storefront exposes a single "Na skladě" checkbox and no level at all
([docs/shoptet-audit.md](docs/shoptet-audit.md)).

**Quantity is absent from the interface on purpose.** Adding `quantity(): int` later is
additive; adding it now would force this implementation to invent a number it does not have,
and every storefront would render that number immediately. When the append-only ledger lands
it is a *different implementation* of the same interface, plus a separate counting interface —
so a caller that only needs sellability never depends on one that can count.

`Availability` is an enum of four cases, of which P0 returns two. `on_backorder` and
`pre_order` exist in the contract from the start, are published in the OpenAPI schema, and are
never returned by the flag implementation — a boolean cannot distinguish "none now, more on
Tuesday" from "none, and none promised", and guessing would publish a fact we do not have. A
client written today therefore already handles the states the ledger will produce, which is
what stops adding one being a breaking change. Same reasoning as `PriceContext` carrying a
customer group it does not yet use.

The published field is a **string enum, never a boolean and never a count**. Reflection sees
only `string`, so the cases are listed in an `#[ApiProperty(openapiContext:)]` — asserted
against `Availability::cases()` rather than a second hand-written list, so a case added and
forgotten fails a test instead of shipping as a state the documentation denies exists.

### Filtering by it: `?availability=`, and what the name settles

`GET /products?availability=in_stock,on_backorder` keeps products with a variant in one of
the named states. Three decisions are baked into that spelling, each refusing a cheaper one:

**The parameter names the state, not a boolean.** `?available=true` reads better today and
cannot survive the ledger: `on_backorder` is sellable without being in stock, so a boolean
would have to pick one of them and would then mean something different once stock is counted.
The four cases are already published on the DTO precisely so a client handles them, and the
filter reuses that same vocabulary rather than inventing a second one beside it.

**Several states are a union, and no state is a default.** Comma-separated values are what
ticking two boxes of one facet means; an equality filter would make that two requests a client
merges itself. And an unfiltered `GET /products` still returns everything — a default hiding
unsellable rows is a trap for every export and integration that never thinks to ask for what
it is not being shown, and it makes "how many products are there" quietly unanswerable. A
storefront wanting sellable-only asks.

**It filters the projection, never `product_variant.available`.** The provider builds a
`ResolvedFilter::anyOf(ProjectedField::Availability, …)`, so the listing agrees with the
product page by construction rather than by both happening to read the same column while
`FlagAvailabilityResolver` is a passthrough. Nothing new materialises it: the projector
already writes an `availability` row per variant at the empty coordinate, and the invalidation
listener already re-projects when the flag changes ([docs/projection.md](docs/projection.md)).
That is why this filter needed no migration and no new resolver — the whole cost was paid by
the projection, which is what that mechanism exists for.

An unknown state is refused with `invalid-query-parameter` rather than ignored, and one bad
state refuses the whole filter: accepting the rest would answer a narrower question than the
client asked, with no way for it to notice. A state nothing is in yet — `pre_order` today — is
a valid ask and an empty page, not a 400.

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

## Code style and static analysis

```bash
make static      # every check: composer validate, YAML lint, ECS, schema validate, PHPStan, composer audit
make fix         # rewrites: ECS formatting, then Rector's safe rules
make rector-dry  # what `make fix` would change, without changing it
```

`make static` is called by `make ci`, so a tool added to `static-only` is a tool CI runs —
there is no second entry point to remember. Ordered cheapest-first, so a config typo does
not wait behind PHPStan.

**`doctrine:schema:validate` runs here**, and is the only check that catches mapping
drift — entities and database describing different schemas. It needs a migrated
database, which `make ci` has by that point via `init-test`. It was unusable until the
code sequences were declared rather than ignored (see the migrations section): a
validator that fails on every real database is one nobody reads, and the noise trains
people to ignore the one command whose whole purpose is to be believed.

**PHPStan runs at level 9**, configured in `phpstan.dist.neon`. `src/` passes it with
nothing ignored: every `mixed` crossing from Doctrine or the framework into typed code is
narrowed where it enters, rather than cast and hoped for. `phpstan-baseline.neon` holds
**111 errors, all in `tests/`, all one shape** — indexing into a decoded JSON body, which
is `array<string, mixed>` by construction. Ratchet by emptying the baseline, not by
lowering the level.

Two configuration details that are easy to get wrong here:

- **The container XML is under `build/`, not `var/cache/`** — this project splits Symfony's
  cache in two (see `APP_BUILD_DIR` in the Dockerfile). Pointed at `var/cache/test`,
  `phpstan-symfony` finds nothing and *silently stops resolving service ids* rather than
  failing, so the analysis quietly gets weaker.
- **`assert()` is live in dev and test** (`zend.assertions=1`, `assert.exception=1` in
  `frankenphp/conf.d/30-app.dev.ini`), and compiled out in prod. So an `assert()` written
  to narrow a type for PHPStan is an executable claim, not an annotation: one that is
  merely plausible fails a test. `assert(\is_scalar($id))` on a Doctrine array result did
  exactly that — the id column is mapped, so it hydrates as a `Uuid` object.

**ECS enforces PER-CS 2.0 and little else** (`ecs.php`). The codebase was written to PSR-12
by hand before any of this ran, so the job is to stop style being reviewable content, not
to impose a second opinion. Rules on top of the standard each catch something a reviewer
would otherwise have to notice: an unused import, an import list out of order, a missing
`strict_types`.

**Rector is not part of `make static`, deliberately** — a check that rewrites code is not a
check. It runs from `make fix`, so its output is always a diff someone reads. Its skip list
in `rector.php` is the interesting part, because several of its rules actively fight
decisions recorded in this file, or lose information:

| Skipped rule | Why |
|---|---|
| `FlipTypeControlToUseExclusiveTypeRector` | Rewrites `!== null` into `instanceof`, which the section above forbids outright |
| `ClassPropertyAssignToConstructorPromotionRector` | Promotion **drops the comments attached to the property** — it deleted the paragraph explaining `Product::$code`'s deliberately permissive pattern |
| `LocallyCalledStaticMethodToNonStaticRector` | A private helper that reads no state says so by being `static` |
| `SortCallLikeNamedArgsRector` | Named arguments exist so a call reads in the order that explains it |
| `ThrowWithPreviousExceptionRector` | Fills an exception's `$code` from a *different* exception's number |

Rector's own rules ship under namespaces that are not guessable (`FlipTypeControl…` is
under `CodeQuality`, not `TypeDeclaration`); look the class up rather than inferring it, or
the skip silently does not apply — Rector does error on an unknown skip entry, which is the
only reason this was caught.

**`src/Rector/` is excluded from service discovery in `config/services.yaml`.** Rector ships
its own unprefixed `nikic/php-parser`, and reflecting a rule class during container compile
autoloads it, baking Rector's path into the compiled container — a fatal `Cannot declare
interface PhpParser\NodeVisitor` at runtime. Nothing lives there yet; the exclusion is what
keeps adding the first custom rule from breaking the container.

### JavaScript and TypeScript: none, and that is the decision

**No JS/TS toolchain is installed, because there is no JS/TS.** There is no `package.json`,
no `assets/`, and no file of the project's own in any of those languages — the only `.js`
in the tree is API Platform's published Swagger/ReDoc bundle under `public/bundles/`, a
vendored artefact `assets:install` copies.

This core is API-only and stays that way: it publishes a contract, and a storefront or
admin UI is a *consumer* of it, built and linted in its own repository. So there is no
toolchain to retrofit here later either — the expensive order the question was worried
about does not arise, because the frontend never lands in this tree.

If that ever changes, pick the toolchain *before* the first file: **Biome** (formatter and
linter in one, minimal config) rather than the ESLint + Prettier pair, unless a framework
choice forces otherwise.

**Also deliberately absent:** `hadolint` for the Dockerfile and `markdownlint` for `docs/`.
Both were considered and left out — each adds a binary to install in the image for a file
class that changes rarely and is read by humans, and `docs/` is prose whose line-wrapping
rules would be arbitrary. `lint:yaml` earns its place instead because `config/` is where a
typo costs most: a malformed service file surfaces when the container compiles, which in
prod is during a deploy.

## Tests and fixtures

```bash
make ci          # everything, from nothing — what to run before pushing
make test        # phpunit alone
make fixtures    # purge and reload the development catalogue
make migrate     # apply pending migrations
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
`ajajaj:migrations:reset` drops the schema and replays every migration onto it, so that is one command
rather than the drop-then-migrate pair Doctrine needed.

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

**Avoiding `static` is not what scopes a value to a request — the service's lifetime is.** A
shared service is one instance for the life of the worker, so a cache on an instance property has
exactly the lifetime a `static` would; the two differ only in how many workers hold a copy. A
service that memoises anything read from the **database** therefore implements
`Symfony\Contracts\Service\ResetInterface` and nulls the cache in `reset()`: `autoconfigure`
adds the `kernel.reset` tag, and `Kernel::handle()` marks services dirty so the next `boot()`
clears them — which is what makes "loaded once per request" true as written.

`LocaleChainTranslationResolver` is where this was found, and the shape of the failure is why it
took so long: its lookup ends in `?? null`, so a locale missing from a stale table lost its parent
hop **silently** and fell through to the shop default. A well-formed 200 in the wrong language,
varying by which worker answered and how long ago it booted. Nothing errors, and no environment
that runs assertions can see it — worker mode is prod-only, and dev and tests both get a fresh
kernel per request.

**Memoising a property of a *class* needs no reset**, and that distinction is the whole test:
`ContentNegotiationListener`'s resource-class lookup and `OrderedPipeline`'s resolved hook order
are both derived from the compiled container, so the same input always yields the same answer and
nothing of one request's can reach the next. Ask what the cached value is a fact *about* — the
request, or the build.

### The rule is enforced at compile time, not left to reviewers

`StatelessResidentServicesPass` refuses any **shared** service holding a mutable property unless
it is `readonly`, implements `ResetInterface`, or carries `#[StatelessService(because: '…')]`. It
runs at `TYPE_BEFORE_REMOVING`, so it sees the container a deployment actually gets — including a
plugin's services, whose author then meets the rule without having to know it exists. Verified by
reverting the locale-cache fix: the build fails and names the service, so the defect that
prompted all of this could not ship again.

Prefer `readonly` over the interface. PHP then enforces it at every call site rather than a check
doing it here, and it is why most of `src/` is already safe. `#[StatelessService]` costs a written
reason on purpose — there are two, and whoever adds a third should have to argue for it.

**Only shared services are checked**, and only ones something can actually reach. Autowiring
registers every class under the PSR-4 root as a candidate definition, so entities and DTOs sit in
the container without ever being fetched from it; reporting an entity's own fields as worker state
would make the rule absurd and train people to annotate their way past it.

### Tests do not reboot the kernel between requests

`WorkerModeWebTestCase` calls `disableReboot()`, so one kernel, container and service instance
answer every request in a test — as production does. `KernelBrowser` reboots per request by
default, which hands out a fresh container each time and is precisely the environmental difference
that hid the locale-cache defect.

**A test that genuinely needs a cold kernel calls `enableReboot()` on its client and says why.**
That is the escape hatch, and it is the thing to reach for when a test starts failing in a way
that looks like leakage between its own requests — the assertion may be relying on a fresh boot
rather than testing one.

**What this does *not* do is find such bugs on its own**, and the distinction is worth keeping
straight because the switch looks like a guarantee. Catching one needs a second request that
observes state changed after the first, and this suite is shaped one-request-per-test. Measured,
not assumed: with the reboot disabled globally *and* the locale-cache defect reintroduced, all 517
other tests still passed. The guarantee comes from the compiler pass; the reboot setting removes
the environmental difference that would otherwise mask what a test like
`LocaleChainSurvivesWorkerReuseTest` proves.

## `final` is forbidden

**Do not write `final` on a class or a method.** Not in `src/`, not in `tests/`, not on a value
object that "will never be extended".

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

`docs/` is written by a parallel session as well as this one. Prefer adding a new document or a
clearly-marked section over rewriting someone else's analysis.
