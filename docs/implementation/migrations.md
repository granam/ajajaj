# Migrations

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing migrations, the migration runner or a code sequence.**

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

**That alone did not make a port cheap, and the other half is now done too.** The migration
files were raw PostgreSQL with nothing rendering them per platform, so a port hand-wrote the
whole set — the larger half of the work. A **structural** migration now declares what it
changes and the connected platform spells it, so one file serves every engine DBAL supports;
see [docs/platform-rendered-migrations.md](../platform-rendered-migrations.md). What a port
still writes is the frozen history — migrations on `main` are immutable — and the **data**
migrations, which are engine-bound for a reason rendering cannot remove: `uuidv7()`, `now()`
and `ON CONFLICT` are not spellings of one thing, and a row is not a schema object. The claim
is that a new structural migration is *portable*, not that a port inherits ours: pointing
`AJAJAJ_MIGRATIONS_DIR` elsewhere still replaces the whole set.

```bash
make migrate                   # apply what is pending  (ajajaj:migrations:continue)
make create-migration          # write a migration for entity changes, then rename it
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

The trap it introduces, learned in those projects: schema an SQL migration adds but the mapping
does not declare — an index, most often — is proposed for dropping on the next diff and fails the check.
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

It matters because `make create-migration` writes a file whose name has to be changed by hand, so one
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
