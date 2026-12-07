# Migrations render per platform, from a schema the ORM already holds

Follow-up to [database-engine.md](database-engine.md), which promised a port is *tractable* and
listed "its own migration set" as the first thing a port supplies. That was the expensive item on
the list — the other two are one method each — and this document takes it off.

The choice was between **A**, migrations that ask Doctrine to render DDL for the platform in
front of them, and **B**, per-engine SQL sets generated once and committed. **A is what lands**,
scoped to schema migrations. The scope is the whole decision, so it is stated before the
argument: *structural* migrations render per platform; *data* migrations stay raw SQL and stay
per-engine.

## Why A, and why the reasoning is not "one set is tidier"

The information needed to render our schema for another engine is already in the mapping. DBAL's
`Schema` is engine-neutral and `Schema::toSql(AbstractPlatform)` renders it on demand; the
PostgreSQL DDL in `migrations/structures/` was itself produced that way and then frozen. So B is
not a cheaper way of keeping the information — it is N copies of a rendering we can reproduce,
each drifting independently, checked on the one engine CI runs.

Measured rather than argued. Rendering the current entity metadata through `MariaDBPlatform`
produces the whole schema — 11 tables, every index, every foreign key — correctly:

| | PostgreSQL | MariaDB |
|---|---|---|
| `id` | `UUID` | `BINARY(16)` |
| `created_at` | `TIMESTAMP(0) WITHOUT TIME ZONE` | `DATETIME` |
| `is_available` | `BOOLEAN DEFAULT true` | `TINYINT DEFAULT 1` |
| `description` | `TEXT` | `LONGTEXT` |
| indexes | separate `CREATE INDEX` | folded into `CREATE TABLE` |
| foreign keys | `… NOT DEFERRABLE` | `…` |

Every one of those is a spelling difference that a hand-written second set would have to get
right by hand, once per migration, forever. That is the drift `make check-missing-migrations`
cannot see, because it only ever validates the engine it runs against.

## What A costs, stated plainly

**A migration stops being the exact statements that will run.** That is a real loss and the
strongest argument for B: raw SQL is auditable, and a reviewer can read a `.sql` file and know
what production will execute. A rendered migration is read as *intent*, and the statements are
derived.

It is accepted for two reasons. The intent is the thing a reviewer actually needs to check —
whether the column should be nullable, whether the index belongs — and the rendering is DBAL's
job, exercised by every Doctrine project. And the loss is bounded by the scope below: the
migrations where the exact statement matters most, because they touch *data*, are precisely the
ones that stay raw SQL.

## The scope, which is the decision

**Structural migrations render.** They describe tables, columns, indexes, foreign keys and
sequences — things `Schema` can hold and every platform can be asked to spell.

**Data migrations do not.** `migrations/basic-data/2026-08-31-185500-super-admin-role.sql`
inserts the `super-admin` role with `uuidv7()`, `now()` and `ON CONFLICT (name) DO NOTHING`.
None of those three is a dialect difference:

- `uuidv7()` is a PostgreSQL function that MariaDB does not have, and the port replaces it along
  with `EntityIdGenerator`;
- `ON CONFLICT` is `INSERT … ON DUPLICATE KEY UPDATE` on MySQL, with different semantics;
- there is no `Schema` object for a row.

So a data migration is engine-bound in the same way `SequenceCodeGenerator` is, and pretending
otherwise would put an abstraction over the two statements where it buys nothing. A port supplies
its own `basic-data`, which is a handful of inserts rather than a schema.

**This is why the answer is not simply "A".** The issue framed A and B as whole-set alternatives;
the useful answer is A for the half that can be rendered and B — per-engine, hand-written — for
the half that cannot. Applying A to everything would need a PHP DSL for inserts that renders
upserts per platform, which is a second ORM, for six rows.

## Where the boundary actually falls: a sequence is not a dialect

The most useful thing verification produced, and the reason the scope has a third clause.

`MariaDBPlatform::supportsSequences()` is `false`. `product_code_seq` exists because
`SequenceCodeGenerator` draws codes from it, relying on `nextval` never returning a value twice
*even when the surrounding transaction rolls back* — the guarantee
[database-engine.md](database-engine.md) already says a port cannot inherit. That is not a
spelling this design can paper over.

**DBAL does not protect you here, and assuming it does is the trap.** It looks as though the
library refuses an object the platform lacks, and from `Schema::toSql()` it does — `NotSupported`,
naming `getCreateSequenceSQL`. But the renderer calls `AbstractPlatform::getAlterSchemaSQL()`,
which wraps every sequence branch in `if ($this->supportsSequences())` and therefore **omits the
object in silence**. Measured on `MariaDBPlatform`: zero statements where `toSql()` throws.

A silent omission is the worst outcome available. The migration is recorded as executed, the
database is missing something the mapping expects, and `doctrine:schema:validate` then fails on
every port — the exact failure declaring the code sequences removed.

So the refusal is ours: `PlatformSchema::createSequence()` throws `SequencesNotSupported` on a
platform that has none, turning the silent omission into a named failure at the moment the
migration declares it. The rule that follows is **a rendered migration declares the schema
objects the platform supports, and a port that replaces a generator drops the declaration behind
it** — a migration serving both engines asks `supportsSequences()` first, and a port on MariaDB
supplies a `CodeGenerator` needing no sequence and so has none to declare.

> **What the first port did** ([mariadb-port-run.md](mariadb-port-run.md)): it does use a sequence,
> because MariaDB has them; only DBAL's platform does not. So it creates the sequence in its own
> `.sql` migration, which no rendered migration or schema check covers.

## Writing one: declare conditionally

A migration receives the schema the database **currently has**, not an empty one, and DBAL
throws rather than merges — `addIndex()` on an index already present answers
`IndexAlreadyExists`. So a migration states its outcome:

```php
if (!$product->hasIndex('idx_product_created_at')) {
    $product->addIndex(['created_at'], 'idx_product_created_at');
}
```

This is not the re-run case, which nextras' bookkeeping already prevents — it never replays a
recorded migration. It is the **first** run against a database that already carries the object,
which is exactly what a port migrates: an existing MariaDB database whose schema was built by
hand before this mechanism existed. Without the guard, a port's very first migration aborts with
an error about an index it had just been asked to create. Found by running it against a
migrated database, and pinned by a test.

## The harness could not have connected, and now can

Verifying any of this against MariaDB turned up a defect in the existing seam harness rather
than in this design: the app image installed `pdo_pgsql` and `pdo_sqlite` only, so
`compose.mariadb.yaml` and the `Engine seams` workflow would have failed on their first database
step with `could not find driver` — long before reaching anything they meant to test.
`pdo_mysql` is now installed alongside; it ships in the PHP source tree like `pdo_pgsql`, so it
contacts no registry and the reproducible-build promise is unaffected.

Worth recording because of what it says about the rest: that harness was written, reviewed and
documented without ever being run, which is the state
[engine-seam-verification.md](engine-seam-verification.md) says a seam is in until someone runs
it. The same was true of its harness.

## What this does not change

- **Migrations already on `main` are immutable**, so the five committed `.sql` files stay exactly
  as they are and keep running. This is additive: new structural migrations are rendered, old
  ones are not rewritten. A port therefore still hand-writes an initial set covering the frozen
  history, and gains rendering from here on. That is the honest limit of what one issue can
  deliver against an immutable history.
- **PostgreSQL output is unchanged.** The rendered path produces the same DDL the frozen files
  hold, which is what makes the change safe to adopt without a schema change.
- **The drift guards keep meaning what they meant**, with one re-scoping recorded below.
- **`nextras_migrations.driver` is still a literal** and still moves with the migration set. The
  driver governs the runner's own bookkeeping table, not ours; rendering our migrations portably
  does not make that table portable.

## The guards, re-scoped deliberately

`bin/list-empty-migrations.php` globs `migrations/*/*.sql`, so a rendered migration in another
form is invisible to it — "runs no SQL" is the condition it checks, and a rendered migration's
SQL does not exist until apply time. Both guards keep working, and the re-scoping is:

- **`check-missing-migrations` is unchanged in meaning** — an entity change with no migration
  behind it — and still validates only the engine it runs against. Rendering does not let it
  speak for another engine, and claiming otherwise would be the most dangerous thing this
  document could say.
- **`check-empty-migrations` extends to rendered migrations**, but asks a narrower question:
  whether the file returns a `SchemaMigration` at all. The fuller "declares no schema change"
  needs the schema the database currently has, which that check deliberately does not have — and
  at runtime it is indistinguishable from a guard that is simply satisfied, so nothing refuses it
  there either. What is caught is the mistake actually made: a file committed before it was
  filled in, which returns `1` from a bare `require`.

## What is left open, deliberately

Two gaps found in review. Both are real, both are recorded rather than quietly fixed, because
each is a decision rather than an oversight.

**`make create-migration` still writes `.sql`, so the rendered form is opt-in by hand.**
`StructureDiffGenerator::getExtension()` returns `'sql'`, the Makefile globs `*-rename-me.sql`,
and `check-missing-migrations` tells the author to rename the generated file and commit it. A
developer adding an entity column therefore follows that instruction and commits exactly the
frozen-PostgreSQL file this change set out to stop producing.

Left as it is because generating the rendered form means generating *code* — a `Schema`
mutation reconstructed from a `SchemaDiff` — and a generator emitting PHP that must then be
hand-edited is a different piece of work from the mechanism itself. The mechanism has to exist
before it can be worth generating into. Until then a rendered migration is written by hand,
which for a schema change is a few lines.

**A port does not yet inherit these migrations.** `AJAJAJ_MIGRATIONS_DIR` replaces the whole
set rather than adding to it, so the MariaDB harness pointed at `/app/var/port/migrations` never
sees `migrations/structures/*.schema.php`. What this change delivers is that a rendered
migration *can* serve both engines; what it does not deliver is a mechanism by which a port
receives ours. Inheriting would need the rendered files kept as a group the port composes with,
which changes what "replaces ours rather than adding a group beside it" means and belongs with
whoever writes the first real port.

So the honest claim, and the one made everywhere else in this change: a *new structural
migration is portable*, where before it was PostgreSQL. Not that a port is now free.

> **The first port copies them** ([mariadb-port-run.md](mariadb-port-run.md)): both rendered
> migrations applied to MariaDB unchanged through the runner. Inheriting them is still open.

## Out of scope

Rewriting the committed migrations, a compatibility matrix, and any promise that a port works.
The line from [database-engine.md](database-engine.md) holds: this makes a port cheaper, not
ours.
