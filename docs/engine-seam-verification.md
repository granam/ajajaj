# Verifying the engine seams

Follow-up to [database-engine.md](database-engine.md), which made a port to another SQL engine
*tractable* and put "testing against other engines, a compatibility matrix, or any promise that a
port works" out of scope. This buys back the part worth having — evidence that the seams are
**sufficient** — without turning it into a promise.

The gap is specific. That document wrote down three seams and audited `src/` to three raw SQL
statements, but everything it concluded was derived from reading DBAL and our own code. Nothing was
run. While building it the reasoning was wrong twice — `nextras_migrations.driver` looked like it
could follow the same env var as `dir`, and the id-generator seam was described as failing silently
when it fails loudly — and both times only running it revealed that. A seam nobody has exercised on
a second engine is in exactly that state: plausible, and unverified.

## What was already known, and what checking it changed

The three candidate targets are not equally interesting, and one of them turns out not to be a
candidate at all. Verified against the installed `doctrine/dbal` and `nextras/migrations v3.5.0`
rather than inferred:

| | DBAL sequences | Native UUIDv7 | Migration runner driver |
|---|---|---|---|
| **MariaDB** | No | No (`UUID()` is v1) | **`mysql` — ships** |
| **SQL Server** | Yes (`getCreateSequenceSQL`) | No (`NEWSEQUENTIALID()`, different guarantee) | **None** |
| **SQLite** | No | No | **None** |

The first two columns are what the issue predicted and they hold. The third column is the one that
was not checked before, and it changes the plan.

### The fourth seam nobody had counted

`Nextras\Migrations` ships **exactly two drivers** — `MySqlDriver` and `PgSqlDriver` — and the
bundle's extension resolves `nextras_migrations.driver` against a compile-time map holding only
`mysql` and `pgsql`. There is no SQL Server driver and no SQLite driver, in the library or the
bundle.

That matters more than a missing dialect, because the driver is not about *your* migrations. It is
how the runner creates and locks **its own bookkeeping table**. So a port to SQL Server does not
merely write its own migration set and change one config line, as `database-engine.md` describes:
it must also supply a `Nextras\Migrations\IDriver` implementation, or replace the migration runner
outright.

**So the promise in `database-engine.md` — "three things, and nothing else" — is incomplete, and
this is the first thing verification bought.** It is exactly right for MariaDB and wrong for every
engine outside that two-driver map. The list is now three things *plus a migration-runner driver
where nextras has none*, and that document has been corrected to say so.

It also reorders the targets on cost rather than on interest, which is the opposite of what the
issue assumed.

## The decisions

### 1. Shape: the hybrid, harness in-tree and implementations out of tree

Of the three shapes the issue named, the hybrid is right, and the reason is narrower than "best of
both".

The in-tree half is the **harness**: a compose override per engine, a dispatch job, and the subset
of the suite that is engine-agnostic. Keeping it here means a change to a seam and the thing that
verifies it land in one commit, which is the property that stops verification rotting silently.

The out-of-tree half is the **implementations** — `EntityIdGenerator`, `CodeGenerator`, the
migration set, and now possibly an `IDriver`. This is not a tidiness preference. It is the only
shape that can answer the actual question, because an implementation living inside this repository
can reach past the seams to compensate for them, and would therefore prove nothing about whether
the seams are sufficient. A port that cannot reach in is the only kind whose success is evidence.

That also settles the tension the issue flagged about putting non-PostgreSQL fixtures in a core that
just declared it does not support other engines: the core gains a harness that can point at an
engine, and no engine-specific implementation. The declaration stands.

### 2. SQLite is out, and not for the reason it looked like

SQLite is not a portability target, and it is not a test-fixture story either — so it is out of this
issue entirely rather than deferred to another one.

As a production target it fails on the premise: no concurrent writers, which is the entire basis for
`nextval` being safe and for worker mode having many concurrent requests. The issue already said
that.

As a *fast test fixture* — the tempting reason to keep it — it fails on something the issue did not
have: nextras ships no SQLite driver, so the suite's `migrations:reset` path could not run at all
without writing one. A fixture that requires implementing a migration driver is not a fixture. And a
test suite moved onto an engine with no concurrent writers quietly stops covering the concurrency
that both generators exist to guarantee, which is worse than slow.

### 3. MariaDB first and alone; SQL Server documented, not built

**MariaDB is the whole of the first pass.** It has neither sequences nor UUIDv7, so it exercises
both generator seams properly; nextras drives it; and it is the engine a third party is most likely
to arrive with. Everything needed to attempt it exists today.

> **Corrected by the first run** ([mariadb-port-run.md](mariadb-port-run.md)). MariaDB has had
> sequences since 10.3; "no" in the table above is about DBAL's platform. 11.4 has no `UUID_v7()`,
> 11.8.10 has one. "Everything needed to attempt it exists" was not so: the harness could not
> finish a run.

**SQL Server is deferred, and its cost is now recorded rather than guessed.** The issue wanted it as
a control case — testing whether `SequenceCodeGenerator` is genuinely PostgreSQL-specific or merely
written that way, which is a real question and still worth answering. But the price is no longer
"implement two interfaces": it is two interfaces plus a migration-runner driver, which is a
substantially larger piece of work than the control case justifies on its own. Recorded here so
whoever picks it up starts from the real number.

### 4. What triggers a run: `workflow_dispatch`, and never the PR check

Manually triggered, on a GitHub-hosted runner like every workflow here, and explicitly outside the
pull-request path.

The reason was first a constraint: CI ran on a self-hosted runner on a 4 GB vpsFree LXC guest that
also ran this project's deployed stage stack, with one Docker daemon and one set of container names,
so a matrix across engines on every pull request was not on the table. That runner was retired on
2026-12-08 (no self-hosted runner can serve a public repository safely), and the constraint went
with it. What still keeps this off the pull request is that a run checks a port, chosen when it is
dispatched, rather than the pull request's own code.

A schedule was rejected over `workflow_dispatch`: a periodic run produces
failures nobody asked for at times nobody is watching, and the first thing that happens to a red
scheduled job nobody owns is that it gets ignored. Manual triggering keeps a run attached to a
person who wanted the answer.

The rot the issue correctly predicted — the first run after a long gap failing for reasons unrelated
to the change that prompted it — is accepted rather than solved. It is the honest cost of not
running continuously, and the alternative costs the PR check.

## What a run has to assert

Naming these matters, because "run the tests against MariaDB" is the version that produces a green
tick and no information. A run asserts, in order, and each assertion runs regardless of what the
ones before it found:

- migrations from **that engine's own set** apply from nothing (`migrations:reset`);
- `doctrine:schema:validate` passes afterwards — the check that catches mapping drift, and the one
  that is genuinely engine-specific;
- the catalogue endpoints answer and the API contract test passes — **the published contract must
  not vary by engine**, which is the single most important assertion here;
- the honest negative: what *fails*, recorded rather than fixed;
- and **last**, fixtures load, which exercises both generators for real rather than in isolation.

Fixtures come last because `tests/bootstrap.php` runs `migrations:reset` on *every* PHPUnit
invocation, dropping the schema and replaying it. Loaded before the test steps they are destroyed by
them, and the step then asserts nothing beyond "the command exited 0" — so the position is
load-bearing rather than a matter of reading order.

The honest negative is a rule, not a caveat. A port that cannot do disjunctive facet counts is
information about where the seam actually sits; papering over it converts the only useful output of
this exercise into a green tick.

> **The third assertion is weaker than it reads.** A port left on MariaDB's case-insensitive default
> changes what the API answers, and the contract step stays green
> ([mariadb-port-run.md](mariadb-port-run.md#a-collation-changes-the-published-contract-and-the-contract-step-stays-green)).

## Out of scope

Making any of this block a pull request, and publishing a compatibility matrix that implies support.
The line from [database-engine.md](database-engine.md) holds unchanged: this makes a port
verifiable, not ours.
