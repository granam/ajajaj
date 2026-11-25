# Idempotency

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing the idempotency listener or its store.**

## Idempotency: a key claimed atomically, and a stored answer replayed

**`POST /products` honours `Idempotency-Key`**, so a client that times out and retries gets
one product rather than two. [docs/write-api.md](../write-api.md) carries the reasoning;
this is what bites while writing code.

**The reservation is one atomic claim, and that is the whole mechanism** (`HSETNX`, then
`EXPIRE`, in one Lua script). Deduplication is a race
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
reintroduce the window the atomic claim exists to close.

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
