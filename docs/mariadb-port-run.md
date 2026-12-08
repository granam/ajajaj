# The first MariaDB port, and what its run found

The record of the first port run against the harness in
[engine-seam-verification.md](engine-seam-verification.md). The promise it tests is in
[database-engine.md](database-engine.md): that a port is *tractable*.

The port is kept in this repository, on branch `mariadb-port` (a history of its own) and tag
`mariadb-port-2026-11-28`; dispatch the workflow with `port-repository: granam/ajajaj` and
`port-ref: mariadb-port`. It predates later core migrations, so a run now fails from "Mapping
matches the schema" on: the port has no `refresh_token` table.

**On 2026-11-28 it was tractable, and the list of what a port supplies was too short.** A port
kept apart from the core's history migrates MariaDB from nothing, loads the fixtures and passes
all but one of the contract tests. Getting there took more than the three listed things, and one of
the missing ones changes the published contract without any test noticing.

## How it was run

Locally on 2026-11-28, with the workflow's compose set (`compose.yaml`, `compose.ci.yaml`,
`compose.mariadb.yaml`, so the CI memory caps applied) and its steps in its order, against
MariaDB 11.4.13 and PHP 8.4.28. **The `Engine seams` workflow itself has not run it.**

| Step | Result |
|---|---|
| Migrations apply from nothing | passes: all 8, the two rendered ones included |
| Mapping matches the schema | **fails**: one statement, [the text index](#an-index-only-postgresql-accepts) |
| The published contract is unchanged | **303 of 304**; the one reads a sequence with PostgreSQL SQL |
| Everything else | 773 tests, 86 errors, 2 failures. [Without one test](#the-core-tests-a-port-cannot-pass): 772, 4 errors, 1 failure |
| Fixtures load | passes, drawing ids and codes from the port's generators |

## What the seams did not cover

### A collation changes the published contract, and the contract step stays green

MariaDB 11.4.13 compares text with `utf8mb4_uca1400_ai_ci` by default, which ignores case and
accents. The same requests to the same code answered differently:

| Request | PostgreSQL | MariaDB, default | The port, `utf8mb4_nopad_bin` |
|---|---|---|---|
| create `probe-a` after `Probe-A` | 201 | 422, a duplicate | 201 |
| `GET /products/PROBE-A` | 404 | 200 | 404 |
| `GET /products/Probe-A%20` | 404 | 200 | 404 |
| codes in `?sort=code` order | `A-2 B-4 Probe-A Z9 _u a-3 b-1` | `_u A-2 a-3 b-1 B-4 Probe-A Z9` | as PostgreSQL |

(The PostgreSQL and port listings also end in `probe-a`, which only they accepted.) The table comes
from a throwaway probe. The contract step gave the same 303 of 304 with the default collation as with
the binary one, and the suite without [the test that distorts it](#the-core-tests-a-port-cannot-pass)
gave 4 errors and 1 failure in 772 under both. **So "the published contract must not vary by engine"
is not something that step can currently show.**

**A port needs a binary, no-pad collation**, named in its own `CREATE TABLE`s and set as
`doctrine.dbal.default_table_options` for the tables rendered migrations create.

One thing the same probe showed about PostgreSQL: the test database reports `en_US.utf8` with the
libc provider on `postgres:18-alpine`, and still ordered by code point. Nothing in the core pins the
collation, so that order is a property of the image. No other PostgreSQL build was tried.

### The core binds ids as strings

PostgreSQL's `UUID` column accepts an id in its 36-character form. Doctrine maps `uuid` on MariaDB to
`BINARY(16)`, and two places in the core then break:

- **`DoctrineProjectionWriter` fails loudly:** `Data too long for column 'variant_id'`. With it the
  contract step ended in 235 errors and 15 failures out of 304 tests, every one of the 235 errors
  this one.
- **`TokenStorageViewerResolver` fails silently.** It binds the user entity into DQL with no type, and
  the query matches nothing. With the writer replaced, writes answered 403 to accounts holding the
  permission. Checked directly on `BINARY(16)`: bound as the resolver binds it, the query found 0 of 1
  role assignments; bound as the id with its `uuid` type, 1. Binding the id as a string is no fix: the
  same query found 0, and a `DELETE` removed nothing, neither with an error.

The port answers both by mapping `uuid` to MariaDB's native `UUID` type (10.7 and later), which takes
the string form. On 11.4.13 it also sorted UUIDv7 values in time order. Replacing the two services
would have worked only until the next query that passes an id without its type, and that one can fail
as quietly as the resolver did.

### There was nowhere to re-point a service

"Point one service at it" had no place to be written. `config/packages/` loads before
`config/services.yaml`, which overwrites it, and in the test environment the only later file is the
core's own `services_test.yaml`. **Changed here:** the kernel now loads `config/overrides/` last, in
every environment.

### The code sequence listener has to go, sequences or not

DBAL's `MariaDBPlatform` cannot render a sequence, so with `CodeSequenceSchemaListener` in place
`doctrine:schema:create` throws `NotSupported`. DBAL cannot read MariaDB's sequences either. The port
therefore drops the listener, its sequence exists only in its own `.sql` migration, and **no schema
check covers it**.

### An index only PostgreSQL accepts

`idx_product_projection_text_value` covers a text column with no prefix length. MariaDB refuses it
(`Specified key was too long`). The port indexes the first 255 characters, so
`doctrine:schema:validate` reports that one difference. It is left reported: the mapping is the
core's, and a `lengths` option on that index is the likely fix, not tried here.

## What turned out better than expected

**MariaDB has sequences, and keeps the code guarantee.** The documents behind this port said it had
none. That is true of DBAL's MariaDB platform, not of the engine, which has had them since 10.3. The
port draws codes with `NEXTVAL`. On two connections with both transactions open it drew `000001` and
`000002`, and after both rolled back the next code was `000003`. No counter table, and no weaker
guarantee. The sequence has MariaDB's default `CACHE 1000`; what a server restart does to it was not
tried.

**What does not carry over is creating a sequence on the fly.** On MariaDB
`CREATE SEQUENCE IF NOT EXISTS` commits the open transaction, **even when the sequence exists**. The
core's `SequenceCodeGenerator` runs that statement on every draw. On MariaDB it then fails on its
`nextval('…')` syntax, with the caller's earlier rows already committed.

**Rendered migrations work through the real runner.** Both `.schema.php` migrations applied to
MariaDB unchanged: an added index, five index renames and a column rename. The port still had to
*copy* them, as [platform-rendered-migrations.md](platform-rendered-migrations.md) predicted.

**A newer MariaDB could keep one database clock.** 11.4.13, which the harness runs, has no
`UUID_v7()`, so the port makes ids in PHP. 11.8.10 has the function.

## The harness could not have finished a run

It had never run. These are fixed in this change:

- the app's database user could not create the test database, so the first assertion failed;
- nothing made a port's PHP classes autoloadable: the workflow now installs the port as a Composer
  path package, which changed nothing else in the lock file;
- a failing step skipped every later one, so the index difference would have hidden the contract
  tests and the fixtures;
- installing that package would also have downloaded unpinned code, either whatever else a port
  required or Symfony Flex's recipes: the step now runs with Packagist, Composer plugins and Composer
  scripts off, so such a requirement fails it;
- the job's own token reads only this repository, so a private port needs another. The workflow now
  takes the secret `ENGINE_SEAMS_PORT_TOKEN`, which has not been exercised;
- the final restore now covers `composer.json` and `composer.lock`, and removes the port's source
  from the persistent runner. That is not isolation: once a port's code runs, it can rewrite the
  host-side `bin/` wrappers and `.git/`, which this job and later ones execute. The runner host is
  only as trustworthy as the port.

**One risk is unchanged.** The workspace is mounted writable into the container, so a port's code can
reach the runner host. Dispatch only a port you would merge.

Since 2026-12-08 every workflow runs on a GitHub-hosted VM that is discarded after the job, so the
self-hosted runner, its stage stack and the final restore step are gone.

## The core tests a port cannot pass

Each runs PostgreSQL SQL, asserts what only the PostgreSQL implementations do, or needs DBAL to
list sequences, which it cannot on MariaDB.

| Test | Why | Checked on MariaDB another way |
|---|---|---|
| `ProductCodeTest::a_rolled_back_creation_does_not_hand_its_code_to_the_next_product` | builds `SequenceCodeGenerator` | yes, the guarantee above |
| `IdempotencyTest::a_replay_draws_no_code_from_the_sequence` | selects `last_value` | **no** |
| `ProjectionTest::a_rebuild_across_several_batches_projects_every_variant_once` | `IS DISTINCT FROM` | **no** |
| `CodeSequenceSchemaTest::doctrine_expects_every_declared_code_sequence` | the port drops the listener | does not apply |
| `CodeSequenceSchemaTest::a_migrated_database_has_every_declared_code_sequence` | DBAL cannot list the sequences | codes were drawn from the migrated one |
| `EntityIdGeneratorSeamTest::the_postgresql_generator_produces_a_uuid_v7` | asserts the PostgreSQL generator | does not apply |

**The first one distorts everything after it.** Its `CREATE SEQUENCE` commits the transaction DAMA
wraps tests in. Besides its own error, that accounts for the difference between the two "everything
else" results: 81 errors and one failure in tests that pass once it is left out.

## Left open

- Binding ids with their type in the two places above would let a port keep Doctrine's `BINARY(16)`.
- A contract test with two codes differing only in case would make the contract step notice a
  collation. The log-in added since looks users up by e-mail, which the default collation would
  also make case- and accent-insensitive.
- The six tests could skip, or be written portably, so that "everything else" reads cleanly.
- A port still receives none of the core's new migrations.
