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
| `available` | `BOOLEAN DEFAULT true` | `TINYINT DEFAULT 1` |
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

`MariaDBPlatform::supportsSequences()` is `false`, and rendering a `Schema` that contains one
throws:

```
Doctrine\DBAL\Platforms\Exception\NotSupported:
Operation "AbstractPlatform::getCreateSequenceSQL" is not supported by platform.
```

That is not a spelling this design can paper over. `product_code_seq` exists because
`SequenceCodeGenerator` draws codes from it, relying on `nextval` never returning a value twice
*even when the surrounding transaction rolls back* — the guarantee
[database-engine.md](database-engine.md) already says a port cannot inherit.

So the rule is: **a rendered migration declares the schema objects the platform supports, and a
port that replaces a generator drops the declaration behind it.** Concretely, a sequence enters
the rendered schema only when the platform supports one, and a port on MariaDB supplies a
`CodeGenerator` that needs no sequence and therefore has none to declare. Nothing here weakens
the guarantee: it makes the *absence* of the guarantee explicit at render time, where today it
would be a `CREATE SEQUENCE` statement that simply fails on apply.

The throw is worth keeping rather than catching. A schema that silently dropped an unsupported
object would produce a database missing something the mapping expects, and
`doctrine:schema:validate` would then fail on every port — which is the exact failure the code
sequences were declared to remove.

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
- **`check-empty-migrations` extends to rendered migrations**, which are empty when they declare
  no schema change. Its reason is unchanged: nextras records an empty migration as executed and
  then skips it forever, so it must fail on the pull request rather than the deploy.

## Out of scope

Rewriting the committed migrations, a compatibility matrix, and any promise that a port works.
The line from [database-engine.md](database-engine.md) holds: this makes a port cheaper, not
ours.
