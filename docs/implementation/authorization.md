# Authorization

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing the firewall, tokens, a permission requirement or listener order around them.**

## Authorization: an endpoint names a permission, and the answer is a row

**`POST /products`, `PATCH /products/{code}` and, where offered, `PUT /products/{code}` require
`catalogue.product:write`.** Reads — `GET /products`, `GET /products/{code}`, `/`, `/openapi.json`,
`/health` — require nothing, and that absence is the decision rather than an oversight: a
storefront's listing is anonymous by definition, so requiring a credential there would mean shipping
one into a browser. It is also the trap the availability filter already refuses by defaulting to no
filter — a default that hides rows from whoever did not authenticate is invisible to every export
and integration that never thinks to ask.

**The requirement travels on the operation, in `extraProperties`.** `#[ApiResource]` takes
`Post`/`Patch`/`Put` instances in `operations:`, so there is nowhere to attach another attribute;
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

**`AccessTokenAuthenticator::supports()` returns `false`, never `null`.** Symfony reads `null` as
*lazy* — "authenticate when someone asks who the user is" — not as "no opinion", so returning
it runs the authenticator on every anonymous read and 401s the catalogue. Verified against
`AuthenticatorManager::supports()`, which folds `null` into a `$lazy` flag rather than skipping
the authenticator.

## Tokens: a short JWT names the user, a rotated refresh token renews it

**A request carries an access token: an ES256-signed JWT whose claims are `sub` (the user's id),
`iat`, `nbf` and `exp`, and nothing else.** No roles, no permissions, no e-mail. What the holder
may do is still read from the database on every request (`TokenStorageViewerResolver`), and the
user is loaded on every request too, so a revoked role answers 403 and a deactivated account 401
on the next request, while the token itself is still valid. That is the property Medusa gives up
by reading roles from its JWT, and the reason this design exists (docs/auth.md). Tests pin both.

**`POST /auth/token` exchanges an e-mail and password for an access token and a refresh token;
`POST /auth/token/refresh` exchanges a refresh token for a new pair.** Both are API Platform
operations with a processor, not plain controllers: they are negotiated, documented and
error-rendered like every other endpoint, and needed no OpenAPI decorator of their own. The issue
planned a plain controller and a global decorator; the operation is the simpler of the two. Both
answer `Cache-Control: no-store` (RFC 6749 §5.1).

**Lifetimes: access 10 minutes, refresh 7 days**, the parameters
`ajajaj.identity.access_token.lifetime_seconds` and `…refresh_token.lifetime_seconds`. Taken from
the two surveyed cores that publish theirs: Shopware's `PT10M` access and `P1W` refresh, Saleor's
5 minutes and 30 days. The shorter refresh lifetime of the two, because a refresh renews itself
(each one issues a successor good for another 7 days), so an active client is never logged out by
it, and an abandoned session dies within a week.

**A refresh token is opaque, `ajajaj_` plus 32 CSPRNG bytes, stored only as its SHA-256**
(`RandomOpaqueTokens`, the generator the old API tokens used). The table must not be a list of
working credentials. Not a password hash, deliberately: there is nothing to guess, and a per-token
salt would turn an index lookup into a table scan. The prefix lets a secret scanner recognise one.

**Every refresh spends the token it is given, and a spent token presented again revokes its
whole chain.** Each login starts a `family`; every successor inherits it. Spending is one
conditional `UPDATE … WHERE used_at IS NULL`, so two refreshes racing on one token cannot both
win, and the successor is written in the same transaction: the loser waits on the spent row's
lock, so its `DELETE` of the family sees the winner's successor and takes it too (a probe racing
two refreshes 40 times left 39 successors alive before that). The `DELETE` repeats until it
removes nothing, because one that waited on a row cannot see a successor committed meanwhile. A
replay is recognised before the token's expiry or the account's state is looked at, so a
deactivated account's chain is revoked too; and a refresh a deactivated account is refused
still spends its token, so presenting it again after a reactivation revokes the chain. The access
token is signed inside the same transaction, so a refresh that fails to sign spends nothing and
the client's retry is not taken for a replay. A second use means the token was
copied, and the server cannot tell the copy from the original, so every refresh token of that
family is deleted and the owner logs in again. Access tokens already issued in it are not
revoked: they run out within 10 minutes, the price of not looking each one up. This is the refresh
token rotation with reuse detection that the OAuth 2.0 Security BCP (RFC 9700) recommends for
clients that cannot hold a secret. Another login of the same account is
another family and keeps working. The cost: a client that retries a refresh after losing the
response is logged out. Documented on the operation.

**Every refused token request is one answer, `401 credentials-rejected`, with empty `metadata`:**
an unknown e-mail, a wrong password, a deactivated account, a refresh token unknown, expired or
spent. An unknown e-mail still pays for a password hash, and a deactivated account is checked
after the hash, so timing does not tell them apart either. **Nothing sent to these endpoints is
echoed into a problem**, not even a misspelt member's value: `{"pasword": "…"}` carries a
password, and problem bodies get logged. A 422 names the member and the value's type only.

**The token endpoints sit outside the firewall** (`security: false` on `^/auth/token(/|$)`).
A client refreshing usually still sends the access token that just expired, and the bearer
authenticator would answer that with 401 before the refresh could run.

**A login re-hashes the password when `password_hashers: auto` would choose differently now**
(`needsRehash()`), which is what `security.yaml` promised and nothing did before a login existed.

### Lexik holds the keys; lcobucci/jwt signs

`LexikJWTAuthenticationBundle` is installed and configured, and only its key handling is used:
`secret_key`, `public_key`, `pass_phrase` and `additional_public_keys` through its key loader.
`JwtAccessTokens` signs and verifies with `lcobucci/jwt`, which
Lexik itself uses and which is now a direct requirement. Lexik's own authenticator, token manager
and encoder are deliberately not used:

- **They judge expiry by `time()`** in v3.2.0, the latest release (December 2025):
  `LoadedJWS::checkExpiration()` compares `exp` with the wall clock, so no `MockClock` reaches it
  and the clock rule (`clock.md`) would have an exception. Lexik's `3.x` branch reads
  `Clock::get()` instead since its PR #1204 (February 2026), unreleased as of December 2026; once
  released, this reason is gone and the two below remain.
- **Their failures answer in a body of their own** (`JWTAuthenticationFailureResponse`, `{code,
  message}`), a second error shape beside RFC 9457, and through events rather than an exception
  the one renderer sees.
- **Their token manager writes `roles` and the username into every token**, the opposite of the
  rule above.

Only asymmetric algorithms are accepted (`ES*`, `RS*`): Lexik's HMAC mode signs with the private
key's text as the secret. ES256 is configured: a P-256 key fits an environment variable, and its
signature is 64 bytes against RSA-2048's 256, paid in the `Authorization` header of every request.

**Not `lexik:jwt:generate-keypair`**: for ES256 it makes a key on `secp256k1`, where RFC 7518
§3.4 requires P-256, so every standard verifier refuses the signatures (lcobucci checks only the
key's size, so this application would not notice). `bin/generate-jwt-keys.sh` makes a P-256 pair,
and `JwtAccessTokens` refuses to sign with an ECDSA key on any curve but its algorithm's.

### Keys are generated outside the image and injected

`AJAJAJ_JWT_SECRET_KEY` and `AJAJAJ_JWT_PUBLIC_KEY` hold a path to a mounted secret or the PEM
text itself; `AJAJAJ_JWT_PASSPHRASE` is optional. They default to `var/jwt/private.pem` and
`public.pem`, which `.dockerignore` keeps out of every image. The development entrypoint and
`tests/bootstrap.php` run `bin/generate-jwt-keys.sh`, so a checkout gets a pair on first boot.
Production generates nothing: a deployment without keys answers 500 to its first token request,
and a log line naming the key, rather than signing with a key it never chose. Rotating a key:
deploy the new pair and list the old public key in
`lexik_jwt_authentication.additional_public_keys` until its tokens have expired (10 minutes).
**Those entries must be file paths**: Lexik refuses PEM text there, on every bearer request. A
retired key of another type or size (after a change of algorithm) is skipped; one that cannot be
read fails the request, so a broken one is noticed rather than quietly refusing its tokens.

### The documentation is a test client

`/openapi.json` publishes a security scheme named `jwt` (`http`, `bearer`, `bearerFormat: JWT`),
which gives Swagger UI's **Authorize** dialog a field to paste the access token into, and it says
"JWT" because that is the word a developer searches for. The token is still documented as opaque:
its claims are not part of the contract.

- **The scheme is a decorator** (`AccessTokenSecuritySchemeOpenApiFactory`), because it belongs to
  the document. It only adds a component, so its ordering tag names no position. API Platform's
  `swagger.http_auth` would also add a *global* requirement, marking the public catalogue as
  needing a credential.
- **Each operation that requires a permission names the scheme in its own `openapi:`**
  (`security: [[AccessTokenSecuritySchemeOpenApiFactory::NAME => []]]`), which draws its padlock.
  `AccessTokenSecuritySchemeTest` compares the two both ways, so a new write operation cannot ship
  without one and a public one cannot gain one. It runs again with PUT offered
  (`AccessTokenSecuritySchemeWithPutOfferedTest`): the default kernel has no PUT to compare.
- **The dialog's field takes the token with or without `Bearer `** (any case, stray spaces), and
  an e-mail and password beside it log in through `POST /auth/token` and authorize at once.
  `public/swagger-ui/access-token-login.js` replaces Swagger UI's bearer form for this scheme
  only. API Platform's init script takes no plugin, so the page
  (`templates/bundles/ApiPlatformBundle/SwaggerUi/`) loads the script after Swagger UI's bundle,
  and the script wraps `SwaggerUIBundle` to add itself. The page hands it the scheme name and the
  login path, so renaming the route fails the render instead of breaking the button.
  `SwaggerUiLoginTest` checks the page loads it; what it does was checked in a browser.
- The field keeps the **bare** token: Swagger UI writes `Bearer ` itself.
- `swagger.persist_authorization` keeps the token across a reload, in the browser's
  `localStorage`, production included. Accepted because only the access token goes there, and it
  expires within 10 minutes. The e-mail and password stay in the login form's own state, never
  in the dialog's (which is what gets persisted), and the refresh token the login returns is
  dropped.
- **What is only on this page stays out of the spec**: the scheme's description says nothing of
  the prefix or the login form, because ReDoc and code generators read it too.
- **The algorithm is not documented**, because it is configuration
  (`lexik_jwt_authentication.signature_algorithm`) and clients must not depend on the claims.
- **A documented `example:` is pre-filled by Swagger UI.** The `Idempotency-Key` header had one, so
  every "Try it out" after the first reused the key on a different body and answered `409`. Its
  sample now sits in the description; put no `example:` on a value that must be unique per request.

### What was removed

The opaque API tokens (`user_api_token`) are gone, with every token issued so far; their holders
log in at `/auth/token`. `ajajaj:admin:create` no longer prints a token. A long-lived machine
credential, which the `label` column hinted at, is not offered: a machine logs in and refreshes
like anyone else. If an integration needs one, it is a separate credential type with its own
issue.

### Known gaps

- **Login is not rate-limited**, so the password endpoint can be guessed against, and an
  attempt spends a password hash even for an unknown e-mail. The write limiter counts accounts,
  which a login has not got yet; a limit keyed on the client and the e-mail is still to be built
  ([rate-limit.md](rate-limit.md)).
- **Spent and expired refresh tokens are never deleted**; the table grows by one row per refresh.
  A periodic `DELETE … WHERE expires_at < :now` is the fix, and needs a scheduler this project
  does not have yet.
- **E-mail matching is exact**, so `Admin@example.test` does not log in as `admin@example.test`.
  `User` stores the address as given (RFC 5321 makes the local part case-sensitive); folding
  belongs with registration, which does not exist yet.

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

**`PermissionListener`'s priority is written by hand** (the idempotency and rate-limit
listeners' are too), and the exception is structural rather than an oversight. It must run *below* the firewall — the token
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
