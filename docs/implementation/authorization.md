# Authorization

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing the firewall, tokens, a permission requirement or listener order around them.**

## Authorization: an endpoint names a permission, and the answer is a row

**`POST /products` and `PATCH /products/{code}` require `catalogue.product:write`.** Reads —
`GET /products`, `GET /products/{code}`, `/`, `/openapi.json`, `/health` — require nothing, and that
absence is the decision rather than an oversight: a storefront's listing is anonymous by
definition, so requiring a credential there would mean shipping one into a browser. It is also
the trap the availability filter already refuses by defaulting to no filter — a default that
hides rows from whoever did not authenticate is invisible to every export and integration that
never thinks to ask.

**The requirement travels on the operation, in `extraProperties`.** `#[ApiResource]` takes
`Post`/`Patch` instances in `operations:`, so there is nowhere to attach another attribute;
`RequiresPermission::KEY` is the key, the same shape as `UnversionedRoute::DEFAULT` and for the
same reason — the claim sits on the thing it describes and cannot outlive a rename.

**API Platform's own `security:` argument is deliberately unused.** It evaluates an
ExpressionLanguage string at runtime: the same stringly-typed policy one layer down, and the
one that cannot be checked before deploy. The local counter-example is a booking application's
hundreds of hand-written `security:` expressions, most of them `is_granted('ROLE_ADMIN')` in two
quote styles, plus a `NO_ONE` pseudo-role because "nobody" cannot be said declaratively.

**`PermissionListener` resolves the operation itself, from `_api_resource_class` and
`_api_operation_name`.** Reading the `_api_operation` request attribute is the obvious way and
is wrong: API Platform sets it inside its controller, long after `kernel.request`, so a
listener reading it sees `null` on every request and silently authorizes nothing — while every
endpoint answers exactly as it did before, which is what makes the failure invisible. Found by
probing a real request, not by reading.

Authorizing at `kernel.request` rather than in the processor is also what stops an
unauthenticated caller mapping the write contract: a refused request must not first have its
body deserialized and validated, or the 422 it gets back teaches it which fields exist.

**401 and 403 are different answers to different questions.** A 401 says sending a credential
might help; a 403 says retrying with *this* credential never will. So an anonymous request to a
protected endpoint gets 401 and an under-privileged one gets 403, each as an RFC 9457 problem
documented by the module that raises it — `authentication-required` by Identity,
`permission-denied` by Authorization. `ProblemSchema` learns neither, because it also describes
every member of `errors`.

**The firewall is `lazy`, and `/health` is `security: false`.** Both are load-bearing and both
were found by probing. Without `lazy`, the firewall authenticates every request, so an
anonymous `GET /products` is refused by the entry point before reaching an operation that
required nothing — the public catalogue answers 401. And `security: false` on `/health` differs
from `access_control: PUBLIC_ACCESS` in the case that matters: under `PUBLIC_ACCESS` the
authenticator still runs, so a probe sending a malformed `Authorization` header would be
refused and the container marked unhealthy. A test asserts exactly that case, because nothing
else distinguishes the two configurations.

**`ApiTokenAuthenticator::supports()` returns `false`, never `null`.** Symfony reads `null` as
*lazy* — "authenticate when someone asks who the user is" — not as "no opinion", so returning
it runs the authenticator on every anonymous read and 401s the catalogue. Verified against
`AuthenticatorManager::supports()`, which folds `null` into a `$lazy` flag rather than skipping
the authenticator.

**Tokens are opaque bearer tokens, and only their SHA-256 is stored.** The table must not be a
list of working credentials — a dump or a read-only replica would otherwise hand over every
account. Not a password hash, deliberately: the token is 32 bytes from the CSPRNG, so there is
nothing to guess and a work factor would only slow every authenticated request, while a
per-token salt would turn an index lookup into a table scan. The `ajajaj_` prefix is what makes
a leaked token recognisable to a secret scanner.

The shape is `Authorization: Bearer …` precisely so JWTs can replace the implementation without
a client, a test or a `vary` header changing.

**The first administrator is `ajajaj:admin:create`; the `super-admin` role is a `basic-data`
migration.** That split is the code/data line applied to bootstrapping: a role is data every
environment needs identically, a credential is a secret that must not live in a file. A
migration would bake one password hash into a history `ajajaj:migrations:reset` replays on every
developer machine and every CI run, and cannot prompt for a better one; a fixture cannot do it
at all, since `DoctrineFixturesBundle` is registered for dev and test only. It fails closed — a
fresh production database serves 401 on every write until someone runs the command.

**A `basic-data` migration must be timestamped after the structures it depends on.** Nextras
orders every migration by *filename* across all groups, using the group dependency only to
break ties between identical names (`Engine\OrderResolver::sortFiles`). A basic-data file
timestamped before the table it fills runs first and dies on `relation "role" does not exist`.

**Nothing caches the flattened permission set yet.** `TokenStorageViewerResolver` walks the
role assignments per request, deliberately: under worker mode a set cached on a resident
service is the next request's identity, answered with the previous request's entitlements and
raising no error. The per-session cache is a separate change with its own store.

**Negotiation answers before authorization, and the firewall sits between them.** On
`kernel.request`: `ContentNegotiationListener` at 30, Symfony's firewall at 8,
`PermissionListener` at 6. So a write carrying both an unserveable `Accept` and no credential
answers **406, not 401** — a version this API does not implement is unserveable whoever is
asking, and making that refusal wait for a credential would tell an anonymous client to
authenticate before learning the request was never serveable. The 406 discloses nothing the
client did not itself state.

**`PermissionListener`'s priority is written by hand** (the idempotency listener's are too), and the
exception is structural rather than an oversight. It must run *below* the firewall — the token
storage is empty until the firewall has authenticated, so above it every authenticated request
looks anonymous and every write is refused. But `OrderedListenerPass` emits **one contiguous
block per event**, bounded by the tightest anchor any member names, so declaring
`after: firewall` drags `ContentNegotiationListener` down with it — from 30 to under 8, moving
a listener whose own constraint is `after: router` and whose whole point is answering before
anything else can. The two want opposite sides of one anchor, which a single block cannot hold.

What keeps the number honest is `ListenerAnchor::Firewall`, asserted against the running
dispatcher, plus a test pinning both bounds — authorization below the firewall, negotiation
above it. A plugin adding a `kernel.request` listener that reads the viewer inherits the same
constraint and should say so the same way.
