# ajajaj MariaDB port

A port of the [ajajaj](https://github.com/granam/ajajaj) core to MariaDB 11.4. It lives outside the
core on purpose: an implementation that cannot reach past the core's seams is the only kind whose
green run shows that the seams are sufficient.

It is evidence, not support. What the run found is recorded in the core, in
`docs/mariadb-port-run.md`.

## What it supplies

| Part | Where | Replaces |
|---|---|---|
| Migration set, with `nextras_migrations.driver: mysql` | `migrations/`, `config/packages/` | the core's `migrations/` |
| `EntityIdGenerator` | `PhpUuidV7EntityIdGenerator` | `uuidv7()` |
| `CodeGenerator` | `MariaDbSequenceCodeGenerator` | the PostgreSQL sequence generator |
| A `uuid` column type | `NativeUuidType` | Doctrine's `BINARY(16)` |
| A text collation | `utf8mb4_nopad_bin` | MariaDB's case-insensitive default |
| No code sequence listener | `config/overrides/` | `ajajaj.catalogue.code_sequence_schema_listener` |

The last three are not in the list the core promised when this port was started.

## Guarantees

**Codes: the core's guarantee holds.** A code is a value of a MariaDB sequence, and a drawn value is
never handed out again, rollback or not. Checked on two connections with the transactions open: they
drew `000001` and `000002`, both rolled back, and the next draw was `000003`. Drawing did not commit
the caller's transaction.

- The generator runs no DDL, because on MariaDB `CREATE SEQUENCE IF NOT EXISTS` commits the open
  transaction even when the sequence exists. A new prefix needs a migration before its first code.
- The sequence has MariaDB's default `CACHE 1000`. What a server restart does to cached, unused
  values was not tried.

**Ids: one guarantee is given up.** Ids are made in PHP, so across several application servers they
are only as ordered as those servers' clocks. MariaDB 11.4.13 has no `UUID_v7()`; 11.8.10 has it, so
a port targeting 11.8 could keep one database clock.

**Order of ids.** The native `UUID` type, which 10.6.25 lacks and 10.7.8 has, sorted version 7
values in time order on 11.4.13. Sorting was not tried on another version.

## Migrations are a copy, and have to be kept up

`AJAJAJ_MIGRATIONS_DIR` replaces the core's whole set, so this port receives nothing new by itself:

- the five frozen `.sql` migrations are translated here under the same file names;
- the two `.schema.php` migrations are **verbatim copies**, and applied to MariaDB unchanged;
- `basic-data` is the port's own.

Every migration added to the core needs its counterpart here.

## Running it

In CI, dispatch the core's `Engine seams` workflow with this repository as `port-repository`. The
workflow installs this directory as a Composer path package, copies `config/` over the core's, and
reads the migrations from `var/port/migrations`. It turns Packagist off for that install, so
`composer.json` may require only what the core's lock file already holds.

## Known gaps

`doctrine:schema:validate` reports one difference. The core indexes `product_projection.text_value`,
a text column, without a prefix length. MariaDB refuses that, so the migration indexes the first 255
characters and the mapping still declares the whole column.

Six of the core's tests cannot pass here: they run PostgreSQL-only SQL, assert what only the
PostgreSQL implementations do, or need DBAL to list sequences, which it cannot on MariaDB. One of
them, `ProductCodeTest::a_rolled_back_creation_…`, builds
the core's PostgreSQL generator: its `CREATE SEQUENCE` commits the transaction the test suite wraps
every test in, and dozens of later tests then fail for that reason alone. Leave it out with
`--exclude-filter` to see the real result.
