# Rate limit

[CLAUDE.md](../../CLAUDE.md) keeps the short form of these rules. **Read this before changing the
rate-limit listener or its limiter.**

## The database by default, Valkey when it runs

A limiter is only correct when every container counts in one place. Production may run several
FrankenPHP containers, and a filesystem- or APCu-backed limiter counts per container, so a
configured rate becomes n× the rate, with nothing to show it.

**The default counts in the database** (`DoctrineRateLimiter`), because the core must run on PHP
and an SQL server alone ([Issue #140](https://github.com/granam/ajajaj/issues/140)): every
deployment has one, and every container shares it. One row per account in `rate_limit` holds the
theoretical arrival time. The row is read `FOR UPDATE` inside a transaction, so two concurrent
requests of one account decide in turn. **An account's first request inserts outside that
transaction**: on MySQL/MariaDB, a `FOR UPDATE` that finds no row takes a gap lock, and two
transactions holding one that then insert deadlock each other, even for two different new
accounts, since UUIDv7 ids land in the same gap. Of two first requests, one insert loses on the
primary key, and that one is decided again under the lock and finds the winner's row. The insert
runs in a transaction of its own, so the duplicate cannot abort an outer PostgreSQL transaction.
Only portable SQL through DBAL, so PostgreSQL and MySQL/MariaDB run the same statements, and the
table comes from a platform-rendered migration. `DoctrineRateLimiterTest` drives both races
with connections that really commit (on PostgreSQL only, until CI runs MySQL/MariaDB). No row ever needs deleting: an old arrival time is simply in the
past, and the table holds at most one row per account that has written.
`DoctrineRateLimitSchemaListener` describes the table to Doctrine, which maps no entity to it.

**Valkey is the optional, faster one** (`ValkeyRateLimiter`): one Lua script, no database round
trip or row lock on the write path. `config/packages/rate_limit_valkey.yaml` registers it under
`when@dev` and `when@test`; a deployment that runs Valkey adds its own environment there
(`when@prod: *valkey_rate_limit`) and repoints `ajajaj.api.rate_limiter` to
`ajajaj.api.valkey_rate_limiter`, as `services_dev.yaml` does for the full stack. Production
still needs Valkey for the `Idempotency-Key` store until it has a database default too
([Issue #140](https://github.com/granam/ajajaj/issues/140)). It is a Symfony service alias, not a runtime switch: which store a deployment
counts in is wiring, fixed when the container is built. Valkey's connection is its own, not the
idempotency store's, so a deployment that replaces one of the two stores keeps the other.

**Turning the limit off is wiring too:** point `ajajaj.api.rate_limiter` at
`ajajaj.api.unlimited_rate_limiter` (`UnlimitedRateLimiter`), which allows every request and
stores nothing. The listener still runs: it resolves the viewer (the indexed query below), and a
limited operation that lets anonymous callers through still throws. The two variables then have
no effect, and `/openapi.json` still documents a `429` the deployment never sends. They have no "unlimited" value: more than one request per millisecond
makes every limited write fail (below), and the nearest setting still asks the store on every
write (a row lock in the database, a script call in Valkey). `RateLimitTurnedOffTest` writes
past the budget through a kernel wired this way and finds no `rate_limit` row.

The two that count run the same `RateLimiterContractTestCase` against their real store, and share
the arithmetic through `RateLimitPolicy`. The HTTP tests run the default; dev runs Valkey.

## Not Symfony's rate limiter: its policies read the wall clock

`symfony/rate-limiter` (7.4) computes every decision from `microtime(true)` inside the policy
classes (`FixedWindowLimiter.php:69`, `SlidingWindowLimiter.php:77`, `TokenBucketLimiter.php:70`
and `Window.php:34`, read on the `7.4` branch on 2026-12-07; none takes a clock). So it cannot be
driven by `Psr\Clock\ClockInterface`, which the project's clock rule requires
([clock.md](clock.md)), and `MockClock` cannot move it. That alone rules it out: its atomicity
goes through `symfony/lock`, which does ship shared stores (Redis, PostgreSQL), but whose default
flock and semaphore stores are per container.

The limiter is therefore our own, and small: **GCRA** (the generic cell rate algorithm). It stores
one number per client, the theoretical arrival time. The instant comes from the injected clock:
the database limiter binds it as a parameter, never `NOW()`, and the Valkey one passes it as a
script argument, never Valkey's `TIME`. GCRA allows a burst of the whole limit, then one request per
`interval / limit`, and the time a refused client has to wait falls out of it exactly, which is
what `Retry-After` publishes.

**In Valkey, the key's expiry is the one thing on Valkey's own clock**, so it is set a whole interval longer
than the stored time matters. Set exactly, an application clock running behind Valkey's (another
container's, or a test's `MockClock`) would see the key vanish while it still counted, and the
client would get its budget back early. `ValkeyRateLimiterTest` caught exactly that.

**Time is counted in whole microseconds**, so Lua's doubles (and PHP's integers) add exactly (an epoch in
microseconds is about 1.8e15, below 2^53). Counted in fractional milliseconds, the sums rounded,
and a limit that does not divide the interval (9 or 17 per minute) lost one request of its
burst. The time between requests is rounded **down** to a whole microsecond, so the error only
ever favours the client: a burst at one instant may admit a few more than the limit, fewer than
`interval_seconds` more (59 055 for 59 000 per minute), under 0.1 % at most. That is why a
limit may not exceed one request per millisecond (1000 per second): past it, the excess would
grow beyond that.

## Who is counted, and which operations

- **The key is the viewer's user id** ([authorization.md](authorization.md)), so one account is
  limited however many tokens or containers it uses. Resolving the viewer repeats the indexed
  query authorization already ran, once per limited request, until the deferred per-session
  permission cache makes it free.
- **An operation opts in** with `RateLimited::KEY` in `extraProperties`, as it does for
  idempotency. `EveryWriteIsRateLimitedTest` fails when an operation with an unsafe method does
  not say `true` or `false`, so a new write endpoint cannot ship unlimited by forgetting it; a
  `false` is a decision written beside the operation. It sees only what the test kernel keeps, so
  it runs again with PUT offered (`EveryWriteIsRateLimitedWithPutOfferedTest`); another opt-in
  write needs the same. Every limited operation must also document its `429`. The two anonymous `/auth/token*` operations
  say `false`: there is no account to count. They need a limit of their own, keyed on the client
  (and on the e-mail for a login), against password guessing and against the CPU a login spends on
  a password hash, even for an unknown e-mail. A client key has the proxy caveat below. None exists
  yet.
- **A limited operation must require a permission.** An anonymous caller has no identity to key on,
  and keying on the client IP is wrong behind a proxy without `trusted_proxies`: every caller would
  share one bucket. The listener throws on an anonymous viewer, and the same test checks that
  every limited operation names a permission.
- The default is **120 requests per 60 seconds**, per account: a burst of 120, then 2 per second.
  It is a starting point, not a measured one. `AJAJAJ_RATE_LIMIT_REQUESTS` and
  `AJAJAJ_RATE_LIMIT_INTERVAL_SECONDS` change it. A value below 1, more than one request per
  millisecond, or an interval over 10^9 seconds (about 31 years, a bound with room to spare that
  keeps Valkey's Lua arithmetic exact until about 2190) makes every limited
  request fail with a `LogicException` rather than limiting wrongly, and reads are untouched: the
  check runs when the limiter is asked, not when it is built, because the listener is built for
  every request.
- **The test environment allows 5 per 60 seconds**, so a test reaches the limit in a few writes.
  The tests that do freeze the clock (`ClockSensitiveTrait::mockTime()`), or the budget would
  refill while they run. A test that writes more than 5 times with one account has to as well.

## Where it runs: between authorization and idempotency

`kernel.request` priority **5**: below `PermissionListener` (6), above `IdempotencyListener` (4).
Written by hand, for the reason those two are ([authorization.md](authorization.md)).

- **Below authorization**, because it keys on the viewer, and a 401 or 403 must not spend the
  budget of the account it names.
- **Above idempotency, and this one is a correctness rule.** Below it, a 429 would answer a
  request whose key was already reserved, and the idempotency listener stores every 4xx as the
  answer to replay: the client would get the 429 back for the whole retention window. Above it,
  a 429 reserves nothing, so retrying after `Retry-After` is a first attempt.
- The consequence, documented on `POST /products`: a replay and a `423` count against the budget,
  because the limiter answers before the idempotency listener can.

`RateLimitRunsBetweenAuthorizationAndIdempotencyTest` reads both bounds from the real dispatcher.

## When the limiter's store fails, writes go through

For the database limiter this matters little: a write whose database is unreachable fails
anyway. It fails open on a deadlock or a lock timeout (PostgreSQL's `lock_timeout` included,
which DBAL has no class for), and throws anything else: a lost connection, a missing table, a
missing privilege. **It is meant to run outside any transaction**, as it does at
`kernel.request`. Then a row lock lasts only the limiter's own short transaction, and nothing
but the engine's own timeout bounds the wait (none by default on PostgreSQL, 50 s on MySQL).
Inside a caller's transaction its own become savepoints: locks last until the caller commits,
the gap lock it was built to avoid comes back on MySQL, and in a PostgreSQL REPEATABLE READ or
SERIALIZABLE snapshot a losing first insert cannot see the winner's row (a `LogicException` says
so). The rest of this section is
about Valkey.

The opposite of the idempotency store's choice, on purpose. That store is what stops a retry
creating a second product, so it fails closed with a `503`. A limiter is abuse mitigation for an
account that is already authenticated and revocable, so losing it costs protection, not
correctness: the listener logs an error with the cause and lets the request run. The connection is
resolved through a service locator for the reason [idempotency.md](idempotency.md) gives: an
injected one connects while it is built, and an unreachable Valkey would then fail every write.

**Fail open still costs time**, because every limited write now talks to Valkey, which a write
without an `Idempotency-Key` never did. The connection therefore gives the connect and each read
0.5 s (`$options` in `rate_limit_valkey.yaml`), not the 30 s connect default: a Valkey that drops packets
would otherwise hold every write for half a minute and fill the workers. Resolving the host name
is not bounded by either, and a sentinel URL may spend them on each sentinel it asks (not
measured). With the Valkey container paused (`docker compose pause valkey`), an authenticated
`POST /products` took 0.65–0.70 s. A `timeout` or `read_timeout` in `VALKEY_URL` wins over these.

**Only an outage fails open.** A connection error (`\RedisException`, or Symfony's
`InvalidArgumentException` for a failed connect: `Redis connection failed: …`, or a sentinel with
no master) and an error reply to the script (phpredis returns `false`; the cause comes from
`getLastError()`, such as `READONLY` from a replica, seen in a probe) are logged with that cause.
Symfony raises a URL it cannot use as the same `InvalidArgumentException`, so the limiter lists
the outage messages and throws every other one: a malformed `VALKEY_URL`, an unknown `class`,
`cluster` with `sentinel`, and a database index out of range (which Symfony words as a failed
connect, so it is excluded by name). `ValkeyRateLimiterTest` raises each through a connection
service defined like the real one (a copy of it), so a reworded Symfony message turns it red. A
missing connection service, a missing extension (`CacheException`) or a misconfigured limit is
thrown too. Any other mistake Symfony words as a failed connect (a wrong host, port, password
or sentinel master name, an ACL user denied `SELECT`) cannot be told from an outage, so it fails
open; the idempotency store shares `VALKEY_URL` and answers keyed requests `503`.

Valkey runs with `allkeys-lru` and no persistence, so eviction or a restart forgets a client's
count. That also fails open, and is accepted for the same reason.

## The 429

`/errors/rate-limit-exceeded`, with `Retry-After` in whole seconds (at least 1) and
`metadata.limit` holding `requests` and `seconds`. Both write operations publish the 429 and its
header in `/openapi.json`.

## Not done yet

- **A rate-budget header on every response**, as [docs/priorities.md](../priorities.md) asks. The
  IETF `RateLimit` header fields are still a draft whose syntax has changed between revisions, and
  a header a client parses is a contract.
- **Cost-proportional accounting**: every limited request costs one.
