# Authentication and authorization

Surveyed seven cores in `reference/` — Vendure, Shopware, Medusa, Saleor, Spree, Sylius,
WooCommerce — plus a Symfony booking application the author works on, the closest working
analogue (API-first Symfony, JWT, in production). This records what they agree on, what each got
wrong, and what we take.

Auth is the least reversible decision in this project. A permission vocabulary published to
plugins is a contract, and scope retrofitted into a permission model is the expensive kind of
change. Hence a document before code.

## What the cores agree on

Six of seven name permissions **`resource:operation`** — Shopware `order:read`, Medusa
`product:read`, Saleor `product.manage_products`, Vendure `ReadProduct`, WooCommerce
`edit_products`. Only Sylius has no vocabulary at all.

All of them split the same way: **the permission vocabulary is code, the role → permission
mapping is data.** Admins compose roles at runtime; nobody invents permission names at
runtime.

Three cores independently reached the same answer for multi-store — **scope the role
assignment, not the permission**: Vendure `Role ↔ Channel`, Saleor `Group.channels` plus an
explicit `restricted_access_to_channels` flag, Spree `RoleUser.store_id`. Three independent
arrivals is the strongest signal in the survey.

Everyone checks permissions **declaratively at the transport boundary** — a decorator,
route attribute, or middleware — never `if (canDo())` scattered through services.

And everyone has a super-admin bypass. Medusa's is the cleanest: a wildcard policy `*:*`,
an ordinary row rather than a branch in the checker.

## Decisions

### Identity: one credential entity, two profiles

```
User        credentials, roles          ← the only thing that authenticates
 ↑ 1:1       ↑ 1:1
AdminUser   Customer                    ← who someone is, in the business
              └── may exist with no User at all (guest checkout)
```

Vendure's shape. One authentication path and one place to revoke, while an admin and a
shopper stay different things in the type system.

**Not one shared table.** Saleor puts staff and customers in one `User` with an `is_staff`
flag, and now needs this to answer "who is a customer" (`saleor/account/models.py:131`):

```python
Q(is_staff=False) | (Q(is_staff=True) & (Exists(orders.filter(user_id=OuterRef("pk")))))
```

That query exists solely to undo the conflation. WooCommerce has the same problem with a
worse blast radius — customer rows sit beside site administrators.

**Not two fully separate credential entities** either (Sylius, Shopware), which duplicates
password reset, 2FA, lockout and token issuance twice and lets the two implementations
drift.

`Customer` without a `User` is the important case: guest checkout is the normal path for a
Czech e-shop, and a model that demands a credential row to hold an order forces a fake one.

### Permissions: `module.resource:operation`, generated

```
catalogue.product:read       pricing.price_list:write     order.order:read
catalogue.product:write      pricing.price_list:read      order.order:write
catalogue.product:delete     *:read                       *:*
```

Generated from a resource list × verb list, not hand-invented, so the vocabulary cannot
drift in naming. The `module.` prefix matches our service-ID convention
(`ajajaj.<module>.<thing>`) so a permission and the service enforcing it read alike.

Wildcards are ordinary permissions, per Medusa: `*:*` is super-admin, `catalogue.product:*`
is "everything to products", `*:read` is a reporting account. No special case in the checker.

**Deliberately avoided: the coarse/fine overlap.** Vendure has both `ReadCatalog` and
`ReadProduct`, so every resolver must remember to accept either; forgetting one silently
over- or under-restricts. One granularity, generated.

### Permissions are code, roles are data

A permission is a constant. A `Role` is a row: a set of permissions and (later) a set of
scopes.

Adding a permission must not require a migration. Saleor pays a Django migration per
permission — `0003_add_manage_taxes_permission`, `0168_order_bulk_permission`,
`0039_remove_manage_apps_permission`. Shopware pays a backfill migration per privilege, and
has a whole genre of them for privileges the admin UI forgot
(`Migration1779440795AddMissingAdministrationReadPrivileges`).

Vendure's `PermissionDefinition` is the answer, and it matters more here than there because
plugins are this project's whole point: a plugin declares its permissions in code and they
merge into the vocabulary at boot. `CrudPermissionDefinition('Wishlist')` generates all four.

### Role grouping belongs on the server

Shopware models roles only in the admin JavaScript: rendering one read-only order page needs
~35 privileges listed by hand in `sw-order/acl/index.js`, including incidental reads
(`salutation:read`, `currency:read`) the page happens to join. Every new join is a potential
missing-privilege bug.

Role templates are server-side data here.

### Roles are resolved server-side, per request — never read from the token

Medusa reads roles from the JWT's `app_metadata.roles`, so **revoking a role does nothing
until the token expires**. Vendure keeps a server-side session with a session cache:
revocable *and* fast.

We keep the revocability and leave out the cache. The flattened permission set is read from
the database whenever the viewer is resolved, so a revoked role is refused on the next request.

This document first asked for Vendure's per-session cache. That was dropped on 2026-12-16:

- **There is no session.** The firewall is stateless, and the access token names the user and
  nothing more.
- **It would save little.** Resolving the viewer is one query however many roles the account
  holds. An authorized product write runs it twice, for authorization and for the rate limit,
  and an authenticated product listing once; an anonymous read never runs it.
- **It would put the revocation at risk.** Every change to a role or an assignment would have
  to clear the cached sets it affects (in every container, if the store is per container), or a
  revoked role would keep working until the entry expired, which is the fault this section
  finds in Medusa.
- **A default may need only PHP and an SQL server** ([cheap-hosting.md](cheap-hosting.md)). A
  cache in the database would replace one query with another, and one on the filesystem would be
  per container, where clearing one leaves the others. A faster shared store could only be
  opt-in.

Reopen this with a measurement that shows the query matters. `ViewerResolver` is the seam: a
deployment that wants a cache decorates it.

### Scope is designed in now, implemented later

There is one shop today. The shop needs PL and DE, and the survey's clearest lesson is
that scope retrofitted into a permission model is the expensive change — so `Role` carries
a scope dimension from the first migration, empty meaning unrestricted.

Scope applies to the **role assignment**, not the permission: "manage products, in the
Polish store" is a row, not a code change.

The counter-example is local. That booking application needs exactly this and expresses it as
**hundreds of hand-written `security:` expressions**, most of them `is_granted('ROLE_ADMIN')` — in
both quote styles, so even the literal drifted. The recurring shape is:

```php
security: 'is_granted("ROLE_ADMIN") or (is_granted("ROLE_MANAGER") and is_granted("CAN_ACCESS_STORE", object.store))'
```

Store scoping works there — `CanAccessStoreVoter` is sound — but the policy is compiled into
string literals, so a new role means finding and editing every one of them. There is even a
`NO_ONE` pseudo-role to disable an operation, because "nobody" cannot be said declaratively.

That is the outcome this design exists to avoid: **an endpoint never names a role.** It
names a permission; which roles hold it is data.

## How a check looks

```php
extraProperties: [RequiresPermission::KEY => 'catalogue.product:write'],
```

`PermissionListener` checks that permission against the viewer's flattened set; the viewer
carries its scopes, but nothing checks them yet. Endpoints do not mention roles, and adding a
role is a database row.

## Enforcement beyond the boundary

A route attribute only guards the route. Two of the surveyed cores go further and both are
worth copying:

- **Shopware validates permission strings statically** — PHPStan rules
  (`AclValidPermissionsInRouteAttributesRule`) prove every permission named in an attribute
  exists. The right mitigation for stringly-typed permissions.
- **Shopware also authorizes at the data layer** — `AclWriteValidator` and, more
  interestingly, `AclCriteriaValidator`, which checks the fields a *query* references so
  data cannot leak through association traversal. Relevant to us directly: our `Criteria`
  object is exactly such a surface.

## The pipeline needs a viewer

**Done** — `PipelineContext` now takes a required `Viewer`, and `PipelineCacheKey` folds it
in. What follows is the argument that asked for it, kept because it is why the shape is what
it is.

`PipelineContext` carries `criteria`, `locale`, `currency` — no viewer. But "a plugin
narrows the catalogue for a customer group at Resolve" was the motivating example for
Build-stage hooks (`docs/pipeline-hooks.md`), and it cannot be written today.

Auth is therefore not a bolt-on: the context must carry who is asking, and the cache key
must include it. A response computed for an admin must never be served to an anonymous
visitor.

## Known unsolved: ownership

Vendure's `Permission.Owner`, Saleor's `authorization_filters.owner` and Spree's token
blocks all address the same thing — unauthenticated-but-entitled access to your own cart or
order — and **all three implement it ad hoc per resource**. Saleor's own source concedes
ownership "needs to be defined individually in each case".

Nobody has a declarative answer. This will matter at guest checkout, not before, and is
recorded here so it is a known gap rather than a surprise.

## Mechanism

Symfony's authorization model is **roles-only**: `is_granted()` takes an attribute string,
and there is no native permission or scope concept. Everything above sits on top, in
`PermissionListener`. There is no built-in JWT either — `LexikJWTAuthenticationBundle` remains
the standard and is what that booking application uses.

Token lifetimes, per the two cores that publish them: Shopware `PT10M` access / `P1W`
refresh, Saleor 5 minutes / 30 days. A short access token with a refresh flow is the
consensus; Sylius and Vendure ship no refresh in core.

## What the implementation settled

Added when the model was built, and kept separate from the analysis above rather than folded
into it: everything before this line is what the survey found, and everything after is what
building it decided. Three questions the design deliberately left open, answered against a real
codebase.

### Catalogue reads are public, and the viewer is always part of a cache key

`GET /products`, `GET /products/{code}` and `/openapi.json` require nothing. A storefront's
listing is anonymous by definition, so a credential there would have to be shipped into a
browser or proxied; and a default that hid rows from unauthenticated callers is the trap the
availability filter already refuses, invisible to every export and integration that never
thinks to ask for what it is not being shown.

That does **not** mean the cache key may skip the viewer when nobody is authenticated. Varying
only for authenticated requests is correct exactly as long as no hook varies an anonymous
response — and a plugin narrowing the catalogue for a customer group is the documented
motivating example for Build-stage hooks, so it is an assumption the pipeline exists to break.
Anonymous therefore contributes a literal rather than an absence. It costs nothing: every
anonymous request shares it, so the cache does not fragment.

### The first administrator is a console command; the role is a migration

`ajajaj:admin:create`, with the `super-admin` role seeded by a `basic-data` migration. The
split is this document's own code/data line applied to bootstrapping — a role is data every
environment needs identically, a credential is a secret.

A migration was refused for the user because `migrations:reset` replays it on every developer
machine and every CI run, so every installation would share one known password hash, and a
migration cannot prompt for a better one. A fixture was refused because
`DoctrineFixturesBundle` is registered for dev and test only, making it structurally incapable
of bootstrapping the one environment where the question is hard.

It fails closed: until someone runs it, a fresh production database answers 401 to every write.

### The rate limit came after authorization, keyed on its identity

The hole here is authorization, not volume. An unauthenticated `POST /products` is exploitable
at one request per attacker; a limiter on an authenticated endpoint is abuse mitigation for a
party who is already identified and revocable as a database row.

A correct limiter also needs a **shared** store — under several FrankenPHP containers a
filesystem-backed one silently limits per container, n× the configured rate, invisibly. It is
the database by default and Valkey where it runs, chosen in
[rate-limit.md](implementation/rate-limit.md), and the limit keys on the viewer identity
introduced here.

### Tokens are opaque now, and JWT-shaped from the start

**Superseded**: access tokens are short-lived JWTs now, renewed by rotated refresh tokens, with no
client-visible change to how a request carries its credential. What was decided and why is in
[implementation/authorization.md](implementation/authorization.md#tokens-a-short-jwt-names-the-user-a-rotated-refresh-token-renews-it).
The paragraphs below are kept as the reasoning the bearer shape was chosen by.

`Authorization: Bearer <token>`, with only the SHA-256 stored. The bearer shape was chosen over
HTTP Basic specifically so that replacing the implementation with Lexik changes no client, no
test and no `vary` header.

Not a password hash, deliberately: the token is 32 bytes from the CSPRNG, so there is nothing
to guess and a work factor would only slow every authenticated request, while a per-token salt
would turn an index lookup into a table scan.

### Three things that were found by probing rather than by reading

Each looked correct in code review and was wrong at runtime, which is why they are recorded:

- **`_api_operation` is not set at `kernel.request`.** API Platform resolves it inside its
  controller, so a listener reading it authorizes nothing — while every endpoint answers
  exactly as before, which is what makes it invisible. The listener resolves the operation
  itself from `_api_resource_class` and `_api_operation_name`.
- **A firewall that is not `lazy` authenticates every request**, so the entry point refuses an
  anonymous `GET /products` before it reaches an operation requiring nothing.
- **`supports()` returning `null` means *lazy*, not "no opinion".** `AuthenticatorManager`
  folds it into a `$lazy` flag rather than skipping the authenticator, so an authenticator
  returning `null` for "no credential present" still runs on every anonymous read.

### The pipeline carries the viewer, and the key is published before the cache

`PipelineContext` takes a required `Viewer` — required rather than defaulted for the reason
`createdAt` is required on entities: a default means a forgotten argument silently produces
the anonymous viewer, and the seam then applies only where someone remembered it.

`PipelineCacheKey::forContext()` composes locale, currency, viewer and criteria, and **nothing
consumes it.** That is the point: there is no response cache yet, so the key is published as a
contract whoever builds one cannot quietly omit the viewer from. Three tests fail the moment
the viewer leaves it.

Its components are **length-prefixed rather than joined by a separator**. A separator makes two
different requests collide the first time any value can contain it — today's filter values
cannot, which is precisely why it would go unnoticed until they could. The same lesson
`ProjectionCoordinates::canonical()` records, solved by counting rather than encoding.

Filters are sorted and multi-select facet values are sorted, because naming them in another
order asks the same question; **sorting is not**, because sort order is the answer's order.

### Nothing keeps the permission set between requests

Under worker mode, a set kept on a resident service is the next request's identity, answered
with the previous request's entitlements and raising no error. Why there is no cache in a store
of its own either: [above](#roles-are-resolved-server-side-per-request--never-read-from-the-token).
