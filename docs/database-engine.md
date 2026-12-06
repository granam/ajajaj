# PostgreSQL is the engine, and every place that binds is a seam

**PostgreSQL is the committed engine.** The core targets it, its migrations are written for
it, and decisions recorded elsewhere assume its guarantees. That is a choice rather than an
accident, and it is not re-litigated per deployment.

**But every point where the choice binds is a seam, not a weld.** Someone running MySQL,
MariaDB or SQL Server can substitute an implementation without forking the core.

The distinction is the whole point of this document, and it is narrower than "portable":

- We do **not** promise portability, and we do not test against another engine.
- We **do** promise that a port is *tractable* — a known list of interfaces to implement,
  rather than an archaeology exercise through code that assumed PostgreSQL everywhere.

## Why not just support several engines

Because a core that supports the weakest engine can only publish the weakest contract.
Several decisions in `CLAUDE.md` are PostgreSQL *reasoning* rather than PostgreSQL
*syntax*, so "swap the driver" would silently weaken them rather than translate them:

**Identity.** `PostgresUuidV7EntityIdGenerator` runs `SELECT uuidv7()` because one database has one
clock and we run several FrankenPHP containers — application-side UUIDv7 ordering is only
as good as NTP across those containers. MySQL has no `uuidv7()` at all (its `UUID()` is v1),
and SQL Server's `NEWSEQUENTIALID()` is a different guarantee again. Generating in PHP on
another engine is perfectly reasonable; the *argument the decision rests on* is simply gone.

**Codes.** `SequenceCodeGenerator` relies on `nextval` being transaction-safe and never
returning a value twice, even when the surrounding transaction rolls back. MySQL has no
sequences; the usual substitute is a counter table, which rolls back with its transaction —
so every create waits on the one counter row until the creating transaction ends, and a
rolled-back create's code is handed out again. That is a change of *guarantee*, not
of dialect.

Both are cases where the honest move is to publish the strong contract and let a port decide
what it can honour, rather than to weaken ours pre-emptively for an engine nobody is running.

Also relevant: `ProductSource::matching()` already returns identifiers and names no Doctrine
type (see [data-sources.md](data-sources.md)). OpenSearch was meant to take the interesting
queries out of SQL, which made relational portability look cheap. Since 2026-12-06 it is optional,
and facet counts run in SQL on a default deployment, so the portable query surface grows: the
default facet source has to stay portable, or join the list below.

## What a port actually has to supply

Three things — plus, on an engine the migration runner does not already drive, a fourth. This
list is the promise. **It was too short for the first port:** see
[what that port needed beyond it](#what-the-first-port-needed-beyond-this-list).

**The first of them has since shrunk, and the change is
[platform-rendered-migrations.md](platform-rendered-migrations.md).** A *structural* migration
now declares what it changes and lets the connected platform spell it, so one file serves every
engine DBAL supports — proved by applying the same migration to PostgreSQL and MariaDB rather
than by reading it. What a port still writes for itself is the frozen history and the data
migrations, for the reasons under that heading below.

**The fourth was found by checking rather than by reading, and it is why the count is not simply
three.** `Nextras\Migrations` ships exactly two drivers, `MySqlDriver` and `PgSqlDriver`, and the
bundle resolves `nextras_migrations.driver` against a compile-time map holding only `mysql` and
`pgsql`. That driver is not about your migrations — it is how the runner creates and locks **its
own bookkeeping table** — so an engine outside that map could not run a single migration of yours.
MySQL and MariaDB are inside it and need nothing; SQL Server and SQLite are not. See
[engine-seam-verification.md](engine-seam-verification.md).

**That fourth is now a seam rather than a fork.** It used to mean implementing nextras'
`IDriver` — its contract, its bookkeeping, its assumptions — because nextras was welded to
every caller. The runner is now reached through `Ajajaj\Migrations\MigrationRunner`, so an
engine nextras does not drive supplies *its own runner* and repoints one service id. Nextras
stays the default and remains the recommendation for PostgreSQL and MySQL; implementing
`IDriver` is still open to a port that wants to keep nextras' engine, and is now a choice
rather than the only door.

### 1. Its own migration set — for the frozen history, and the data

**Structural migrations render per platform now**
([platform-rendered-migrations.md](platform-rendered-migrations.md)), so a new one is portable
rather than PostgreSQL — though a port pointing `AJAJAJ_MIGRATIONS_DIR` elsewhere still
replaces the whole set rather than receiving ours, which that document records as open. Two
things do not travel at all, and both are decisions rather than gaps.

**The five committed `.sql` migrations stay frozen**, because a migration on `main` is
immutable — it has already run on every database. They contain `UUID`,
`TIMESTAMP(0) WITHOUT TIME ZONE`, `BOOLEAN` and `NOT DEFERRABLE`, none of it portable, so a
port hand-writes an initial set covering that history and gains rendering from there on.

**Data migrations stay raw SQL and stay engine-bound.** `basic-data` inserts the `super-admin`
role with `uuidv7()`, `now()` and `ON CONFLICT DO NOTHING`: the first is spelt `UUID_v7()` on
MariaDB 11.7 and later and missing before, the third has different semantics under its MySQL
spelling, and there is no schema object for a row. A port supplies its own `basic-data`, which
is a handful of inserts rather than a schema.

```dotenv
AJAJAJ_MIGRATIONS_DIR='/srv/my-mysql-port/migrations'
```

**It replaces ours rather than adding a group beside it.** The two schemas are not
compatible, so running both would build a database neither set describes. Verified: with the
variable pointed at another root, `migrations:reset` runs only the migrations found there and
ignores all three of ours.

**The matching `driver` is a config override, not an env var** — and this is the one piece of
the mechanism that cannot be done from the environment. `config/packages/nextras_migrations.yaml`
holds `driver: pgsql`, and the bundle's extension resolves that value against a compile-time
map of driver classes (`$this->drivers[$driverAlias]`). An env-var placeholder therefore
arrives unresolved and the container fails to compile outright:

> Incompatible use of dynamic environment variables "AJAJAJ_MIGRATIONS_DRIVER" found in
> parameters.

`dir` accepts one only because it is passed through as a plain constructor argument that
stays unresolved until runtime. So a port changes one config line as well as the env var, and
**both have to move together**: the driver decides how the runner creates its *own*
bookkeeping table, so pointing `dir` at a MySQL set while leaving the driver on `pgsql` fails
on the runner's table before reaching a single migration of yours.

**`migrations/ignored.sql` and `doctrine.dbal.schema_filter` are part of the PostgreSQL set,
not universal.** Both state what a schema diff must not touch, in the engine's own
vocabulary: `DROP SEQUENCE … CASCADE` is PostgreSQL syntax, and MySQL has no
`migrations_id_seq` because it has no sequences. A port inherits both unchanged and has to
decide for itself what they should say.

**`make check-missing-migrations` only ever validates the engine it runs against.** It resets
the test database, asks for a diff, and fails if the result is non-empty — against
PostgreSQL. A port has to run its own drift check; ours cannot cover it, and a green run here
says nothing about a MySQL schema.

### 2. An identifier generator

Implement `Ajajaj\Doctrine\EntityIdGenerator` and point one service at it, in `config/overrides/`:

```yaml
services:
    _defaults:
        autowire: true
        autoconfigure: true

    ajajaj.doctrine.entity_id_generator:
        class: My\Port\PhpUuidV7EntityIdGenerator
```

`_defaults` holds per file, and the generator gets its `doctrine.id_generator` tag only from
autoconfiguration: without it, loading any `IdentifiableEntity`'s metadata throws `InvalidCustomGenerator`.

No entity changes. `IdentifiableEntity` names the **service id**
`ajajaj.doctrine.entity_id_generator` in its `#[ORM\CustomIdGenerator]` attribute rather than a class
name, which works because DoctrineBundle autoconfigures the `doctrine.id_generator` tag onto
every `AbstractIdGenerator`, collects them into a locator, and decorates the mapping driver so
the attribute is resolved against it. The ORM's own path would instead do `new $class()` —
no constructor arguments, no container, nothing substitutable.

Most ways of breaking that arrangement fail loudly, and it is worth knowing which do: because
the attribute holds a string that is not a class, anything that removes the service from the
locator — dropping the `AbstractIdGenerator` base class, say — makes the ORM's fallback
`new $definition['class']()` throw `InvalidCustomGenerator` as soon as the metadata loads.

**The one silent failure is the mapping drifting back to a class name.** The ORM then
constructs it, which on PostgreSQL is the right generator anyway, so the ids stay correct
while every substituted generator is ignored. `tests/Doctrine/EntityIdGeneratorSeamTest.php`
pins exactly that, by asserting the attribute's value verbatim and that it is *not* a loadable
class name. It cannot be checked from the metadata afterwards: DoctrineBundle's
`ClassMetadataFactory` consumes both the `instance` key and the generator type it was given
and restores the ORM's own values, so by the time a test can look, the two paths are
indistinguishable.

**Exactly one service may carry the tag for a given generator.** The `Ajajaj\` resource loader
in `config/services.yaml` would otherwise register the generator a second time under its FQCN,
and autoconfiguration would tag that too — so a port re-pointing `ajajaj.doctrine.entity_id_generator`
would leave a second, untouched service still producing PostgreSQL ids. The FQCN is therefore
aliased to the dotted id rather than left to be discovered, and a test asserts the two are one
object.

The return type is `Uuid` rather than `mixed`, deliberately. The choice of engine is the
seam; the shape of an identifier is not. Widening it would push a `mixed` id through every
entity, repository and DTO in the core to buy a portability nobody asked for — an
integer-keyed port is a different core, not a different implementation of this one.

The interface also takes **no entity**, so an id cannot depend on the row being persisted —
Doctrine's own `generateId()` is handed one and this signature drops it. An identifier that
varies with the entity is a natural key, and an entity with one declares it instead of using
`IdentifiableEntity`. Widening this later is additive if that turns out to be wrong.

### 3. A code generator

`Ajajaj\Catalogue\Code\CodeGenerator` is already the seam, so this one is close to done:

```yaml
services:
    _defaults:
        autowire: true
        autoconfigure: true

    ajajaj.catalogue.code_generator:
        class: My\Port\CounterTableCodeGenerator
```

A port also drops `ajajaj.catalogue.code_sequence_schema_listener`. On an engine without
sequences there is nothing to describe, and on MariaDB, which has them, DBAL cannot render the
one the listener adds. A YAML file cannot delete a definition, so redefine the id without its tag.

The interesting part is not the wiring but the guarantee, above — whatever replaces `nextval`
has to say what it does about two concurrent creates.

### 4. A migration runner, but only off the beaten map

Nothing to do on MySQL or MariaDB: `nextras_migrations.driver: mysql` is already in the map, and the
port changes that one line as described above.

On SQL Server or SQLite there is no driver to name, and the port picks one of two doors:

```yaml
# The whole substitution: everything that migrates goes through this id.
ajajaj.migrations.runner:
    class: My\Port\SqlServerMigrationRunner
```

**Implement `Ajajaj\Migrations\MigrationRunner`** — `continue()`, `reset()` and
`create()` — and bring whatever tool you like behind it. The three console commands
(`ajajaj:migrations:continue`, `:reset`, `:create`), `tests/bootstrap.php`, `make migrate` and
`make check-missing-migrations` all resolve through that id, so none of them is edited.

**Or implement `Nextras\Migrations\IDriver`** — `setupConnection`, `emptyDatabase`, the
transaction and lock methods, and the bookkeeping-table queries — and keep nextras' engine with
its bookkeeping table. Narrower, and the better choice when the engine is close to one nextras
already drives.

Either is materially more work than the two generators above, which are one method each. What
the seam changes is that it is *your* work rather than a fork of ours.

### What the first port needed beyond this list

**A port has now run, and the list above was not enough for it.** The evidence is in
[mariadb-port-run.md](mariadb-port-run.md). Where this section and another sentence in this
document disagree, this one is current.

- **Where to re-point a service: `config/overrides/`.** The kernel loads it last, in every
  environment. A definition in `config/packages/` is overwritten by `config/services.yaml`.
- **A `uuid` column that takes the id's 36-character form.** The core binds ids that way. On
  Doctrine's `BINARY(16)` the projection writer fails, and the viewer resolver **silently** finds no
  roles. MariaDB's native `UUID` type, mapped by the port, satisfies both.
- **A case-sensitive, no-pad collation**, if the published contract is to stay the same. MariaDB's
  default changes which codes are duplicates, what a URL finds and how a listing sorts, **and the
  contract tests do not notice**.
- **Dropping `CodeSequenceSchemaListener` is required even with sequences.** MariaDB 10.3 has them
  and its `NEXTVAL` keeps the code guarantee; it is DBAL's MariaDB platform that cannot render
  them.
- **Never create a sequence while generating a code.** On MariaDB `CREATE SEQUENCE IF NOT EXISTS`
  commits the caller's transaction, even when the sequence exists.
- **A newer MariaDB has a version-7 function.** 11.4.13 has no `UUID_v7()`; 11.8.10 does.
- **One index must be built differently:** `idx_product_projection_text_value` needs a prefix length
  there, and `doctrine:schema:validate` then reports it.

## Everything else is already clean, and was checked

Audited rather than assumed. `src/` contains exactly **three** raw-SQL sites, all inside the
two generators named above:

| Where | SQL |
|---|---|
| `PostgresUuidV7EntityIdGenerator` | `SELECT uuidv7()` |
| `SequenceCodeGenerator` | `CREATE SEQUENCE IF NOT EXISTS …` |
| `SequenceCodeGenerator` | `SELECT nextval(…)` |

**No longer the whole list.** `DoctrineProjectionWriter` has since added a `DELETE` and an `INSERT`.
Their SQL is portable to MySQL/MariaDB, but they bind ids as strings, which is not
([mariadb-port-run.md](mariadb-port-run.md#the-core-binds-ids-as-strings)).

No `jsonb`, `ILIKE`, `::text`, `RETURNING`, `ON CONFLICT` or `DISTINCT ON` anywhere else, and
entities use portable Doctrine types (`bigint`, `text`, `uuid`, `datetime_immutable`). The
`CASCADE` occurrences in `src/` are Doctrine `onDelete` mapping, which the ORM renders per
platform.

## Out of scope

Testing against other engines, a compatibility matrix, or any promise that a port works. This
makes a port tractable; it does not make it ours.

## One thing to know before building on the migration configuration

`Nextras\Migrations\Configurations\DefaultConfiguration` is marked `@deprecated` upstream. The
interface behind it — `IConfiguration`, with `getGroups()` and `getExtensionHandlers()` — is
small and **is aliased by the bundle**, so a port can replace the whole configuration rather
than only redirecting a path. Worth knowing before building anything elaborate on the
deprecated class.
