# PostgreSQL and its seams

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing raw SQL, id generation or engine configuration.**

## PostgreSQL is committed, and every place it binds is a seam

**PostgreSQL is the engine this core targets**, and that is a decision rather than a default
nobody revisited — see [docs/database-engine.md](../database-engine.md), which is also the
list a port works from. It is not re-litigated per deployment, and we do not test against
another engine.

**What is promised is that a port is tractable, not that it works.** A port supplies its own
migration set, an `EntityIdGenerator` and a `CodeGenerator`, and re-points services in
`config/overrides/`, which the kernel loads after every other container config file.

**The first port needed two more things** ([the run](../mariadb-port-run.md)): a `uuid` column that
takes the id's string form, and a case-sensitive, no-pad collation. Both are assumptions the core
makes without saying so in code. `DoctrineProjectionWriter` binds ids as strings, and
`TokenStorageViewerResolver` binds an entity into DQL with no type, which on a binary id column
**silently** finds nothing. **A new query that passes an id or an entity without the `uuid` type
(binding it as a string is also wrong) repeats that:** a read or a `DELETE` matches nothing. No test
in the suite notices a case-insensitive collation.

Engine-specific SQL in `src/` belongs only in the two generators. `DoctrineProjectionWriter` is the
other raw SQL there, and its statements are portable to MySQL/MariaDB.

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
