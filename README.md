# ajajaj

A new e-shop core, built from scratch.

## Why

Hosted platforms such as Shoptet show how much a rich e-commerce environment covers: a catalogue
with variants and parameters, B2B price lists, promotions, comparison-shopping feeds, carriers,
invoicing and accounting handover, transactional and marketing e-mail, and a marketplace of add-ons
for the rest. They also show where a closed platform stops: a shop on one cannot extend the domain
model, own the data layer, deploy its own logic, or grow past the ceiling the platform sets.

ajajaj is a *generic* e-shop core that the shop controls. Shoptet's surface serves as a reference
for what a complete environment offers, not as a list to copy: each module has to earn its place
by a need a real shop has, and is designed on its own terms.

Generic does not mean abstract. The design is tested against a real shop (below), and when what
that shop needs conflicts with a generic core, the rule is: **the need is met, but the
shop-specific part goes into a plugin.** A feature that only one shop needs must not become a
shop-specific branch inside the core. That constraint is the whole reason for the plugin
architecture below.

## The catalogue it is designed against

Design decisions are anchored in a real catalogue, not an abstract one: a Czech cosmetics e-shop,
running on Shoptet today. It sells cosmetics: several hundred SKUs across skincare (cleansers,
toners, essences, serums, masks, eye creams, moisturisers, sunscreens, ampoules), body and hair
care, decorative cosmetics, fragrances, gift sets and supplements.

What that catalogue demands of the core:

- **Faceted browsing is the primary navigation, not an add-on.** Products are found by active
  ingredient (collagen, snail mucin, hyaluronic acid, bakuchiol, retinol, niacinamide, vitamin C,
  peptides, ginseng, green tea, aloe, oils), by skin type (dry, oily, acne-prone, combination,
  sensitive, normal), by concern (anti-wrinkle, brightening, hydrating), and by brand — combined
  freely. A product carries many independent parameters and belongs to many taxonomies at once.
  This rules out a design where categories are a single tree and parameters are an afterthought.
- **Multi-currency from day one.** Three currencies are already live, with prices shown side
  by side.
- **Variants** with per-variant price and stock.
- **Gift sets** — a sellable product composed of other products.
- **B2B alongside B2C.** Part of the catalogue is restricted to cosmeticians with a trade licence:
  verified customer groups, group-specific pricing and visibility.
- **Promotions** — a permanent sale section, free shipping above a threshold.
- **Customer reviews.**
- **Editorial content** — bestseller lists, new arrivals, curated selections.

Anything a shop like this relies on that the core cannot do is a gap in the core. Finding those
gaps precisely — clicking through the live shop and the Shoptet features it uses, not guessing — was
the first task of the project ([docs/shoptet-audit.md](docs/shoptet-audit.md)).

## Markets

Czech Republic now. **Poland and Germany later** — and "later" is a design constraint today, not a
future rewrite. Multi-language, multi-currency, per-country tax rules, per-country legal texts,
country-specific carriers and payment methods are structural from the start. Retrofitting
localisation into a core that assumed one country is the single most expensive mistake available
to us, so we do not make it. What we *do* defer is the content and integration work per market —
translations, PL/DE carriers, local payment gateways — not the model that has to hold them.

## Technical direction

Decided:

- **API-first, strictly.** The core exposes an API and nothing else. There is no rendering in the
  core, no template layer, no "and also a controller that returns HTML". Every consumer — the
  storefront, the admin UI, mobile, feeds, integrations, an LLM agent — is a client of the same
  API on the same footing. This is what makes the core reusable, and it is the decision most
  easily eroded by one convenient exception. There are no convenient exceptions.
- **Symfony** as the framework, **LTS releases only** — 7.4 today, supported to November 2029.
  Upgrade burden is what kills cores (`docs/what-people-say.md`), and a branch that loses support in
  a year buys features we do not need at a cost we would keep paying.
- **PostgreSQL** as the primary datastore.
- **FrankenPHP** as the runtime (worker mode; long-lived processes, not per-request boot).
- **Valkey** for cache, sessions and queues — preferred over Redis for licensing.
- **OpenSearch**, optional, for catalogue search and faceted filtering at scale. PostgreSQL alone
  serves facets with live counts; a feature too heavy for SQL is offered only with OpenSearch, and
  says so. The dev stack still starts it. Given the ingredient/skin-type faceting above, search is a
  first-class subsystem either way, not a bolt-on over SQL `LIKE`. OpenSearch
  rather than Elasticsearch because it is Apache-2.0 throughout, where Elastic relicensed to
  SSPL/ELv2 in 2021 — for a core intended to be reused, and eventually deployed by other people, a
  licence restricting offering it as a service is a constraint we would inherit permanently.
- **Docker** for development and deployment.

Open:

- **Frontend tooling is not decided.** Deliberately. The API-first rule means this choice is
  reversible and can be made late, on evidence. It must not be made by accident — no core code
  may assume a particular frontend.

## Running it

Requires Docker. [direnv](https://direnv.net/) is optional but recommended — it puts `bin/` on
`PATH` and exports your UID/GID, so the wrappers below work without a `./bin/` prefix.

```bash
make run     # start the whole stack, print the URLs
make bash    # shell inside the app container
make down    # stop it
```

Two to open first:

- **<http://localhost:19080/>** — in a browser, the API documentation; to a JSON client, the entrypoint.
- **<http://localhost:19080/health>** — liveness.

```json
{"api":"ajajaj","version":"1","mediaType":"application/vnd.ajajaj.v1+json",
 "supportedVersions":["application/vnd.ajajaj.v1+json"],"resources":{}}
```

`/health` reports only what it can observe from inside the process. Backing services are
deliberately not probed: a health check that claims a dependency is up without asking it is worse
than none, and asking properly needs clients that are not installed yet.

`make init` is idempotent: it seeds `.envrc` and `compose.override.yaml` from their `.dist`
templates and waits for every service to report healthy.

| Service       | Container      | Default host port | Why                                 |
|---------------|----------------|-------------------|-------------------------------------|
| FrankenPHP    | `app`          | 19080             | the API                             |
| PostgreSQL 18 | `postgres`     | 19432             | primary datastore                   |
| Valkey 8      | `valkey`       | 19379             | cache, sessions, queues             |
| OpenSearch    | `opensearch`   | 19200             | optional: search and faceting       |
| Mailpit       | `mailpit`      | 19025             | catches outgoing mail in dev        |

Host ports live **only** in `compose.override.yaml`, which is gitignored and copied from
`compose.override.dist.yaml`. Every port is overridable by environment variable
(`APP_HOST_MAPPING_PORT`, `POSTGRES_HOST_MAPPING_PORT`, …). The defaults are in the 19xxx range
on purpose: a developer workstation here typically already runs several other project stacks, and
the obvious ports (5432, 6379, 8080, 9200) are usually taken. Nothing in the tracked compose file
binds a host port, so two stacks never fight over one.

### Container layout: one shared base, two siblings that cannot drift

```
                                   ┌→  frankenphp_dev
dunglas/frankenphp  →  frankenphp_base
                                   └→  frankenphp_prod
```

**`frankenphp_base` carries every layer a production request touches** — the extensions, the ini
files, the entrypoint and Caddyfiles, the vendor install — and both images are built from it. So
the dev image still differs from prod only by what it *adds*, never by what it replaces, which is
the property that matters: development exercises the production layers rather than a parallel set
of its own.

Development used to be derived from prod itself, to guarantee that. It does not need to be, and
the guarantee survives the split because **the only thing `frankenphp_prod` adds below the base is
the application source** — which the dev container gets from a bind mount over `/app` anyway, so
the baked copy was shadowed and unused there.

What the split buys is cache. A Docker layer invalidates every layer built on it, so while dev
descended from that source copy, every commit rebuilt the whole dev stage — a ~22s Xdebug compile
included — for steps that never read a source file. Branching before the copy, a source change
rebuilds nothing in dev at all.

The stage *order* in the Dockerfile is load-bearing for the same reason: the legacy builder
(`DOCKER_BUILDKIT=0`, which the Makefile sets) builds every stage it reaches rather than only the
one `--target` names, so `frankenphp_prod` comes last — otherwise every `make build` would also
pay for a prod cache warmup it then throws away.

`make build` builds dev, `make build-prod` builds prod, and `make run-prod` runs the production
image against the dev stack's backing services so it can be exercised locally.

**`frankenphp_prod`** bakes everything in: vendors installed without dev dependencies, a
classmap-authoritative autoloader, cache warmed at build time, and **worker mode** — the Symfony
kernel boots once and stays resident instead of being rebuilt per request. Opcache is turned up
hard: `validate_timestamps=0`, a 512 MB pool, 65 407 file slots and a 64 MB interned-strings
buffer. Assertions are compiled out with `zend.assertions=-1`, which removes them from the opcodes
rather than skipping them at runtime — a compile-time setting, so it must be right before anything
is cached. The build also generates the API docs, and fails if it cannot.

`validate_timestamps=0` is safe because the **PHP sources** are baked and never rewritten, not
because the container is read-only. It is not: Symfony writes to `var/` at runtime, and that
includes part of `var/cache` itself. `/app/var` is therefore declared a `VOLUME`, keeping runtime
writes out of the container's writable layer.

### `cache_dir` vs `build_dir`

Symfony's kernel reference is unambiguous about the two directories:

- **`kernel.cache_dir`** — "Your application can write data to this path at runtime." It **must be
  writable**.
- **`kernel.build_dir`** — read-only at runtime; it exists "to separate read-only cache (i.e. the
  compiled container) from read-write cache (i.e. cache pools)", and the docs name the Docker
  container as the case for it.

**By default `getBuildDir()` returns `getCacheDir()`** — the same directory unless the kernel
overrides it. And framework-bundle places the filesystem cache pools at
`%kernel.cache_dir%/pools/system` and `/pools/app`, *inside* the directory the compiled container
is warmed into. So out of the box `var/cache/prod` holds both the immutable compiled container and
mutable pools, and it **is** written at runtime.

`App\Kernel::getBuildDir()` therefore overrides it, reading `APP_BUILD_DIR`:

| | path | mutability | opcached |
|---|---|---|---|
| `build_dir` | `/app/build/prod` | baked at build time, read-only | yes |
| `cache_dir` | `/app/var/cache/prod` | written at runtime, on a volume | no |

The override returns Symfony's default when `APP_BUILD_DIR` is unset, so a plain checkout behaves
normally; only the image sets it. Verified in a running production container: `split=YES`,
`build/prod` unchanged after serving traffic.

### Preloading

`opcache.preload` is set by the entrypoint at boot rather than in the ini file, because an
unresolvable preload path is a **startup fatal** and the container preload only exists after
`cache:warmup`.

It points at the generated `App_KernelProdContainer.preload.php` directly, **not** at Symfony's
`config/preload.php` wrapper. That wrapper early-returns for the `cli`/`phpdbg`/`embed` SAPIs, and
FrankenPHP's preloading pass counts as one of them — so going through it preloads **1 script**,
while pointing at the container preload loads **416 (~4.9 MB)**. Measured, not assumed; the failure
is silent, which is what makes it worth writing down.

Worker mode is the reason the core must be written a particular way: **anything holding
per-request state in a static, or in a service that outlives the request, leaks into the next
request.** That is a constraint on the code, not a detail of deployment.

**`frankenphp_dev`** adds Xdebug (`XDEBUG_MODE` defaults to `off`; set `debug` to step through
requests), re-enables assertions (`zend.assertions=1`, `assert.exception=1`) so a broken invariant
is loud where that is useful, and switches the inherited production settings back off —
`validate_timestamps=1`, no preloading, no worker mode — because all three would otherwise serve a
stale copy of a file you just edited. The mechanism is ini load order: `30-app.dev.ini` sorts after
`20-app.prod.ini`, which the base stage installs, so the dev image reads both and the later one
wins. It carries no application source of its own; the bind mount over `/app` is where the code
comes from.

`.dockerignore` matters more than it looks: Docker does not read `.gitignore`, so without it every
build copies `.git` and whatever scratch files are sitting in `var/` straight into the image.

Two settings are deliberately *not* in the prod ini file, because both are startup-fatal when the
thing they name does not exist yet:

- **`opcache.preload`** is written by the entrypoint at boot, only when `config/preload.php` is
  actually present. An unresolvable preload path kills the container on start.
- **`composer install` and migrations** never run at prod startup. A container that builds itself
  starts slow and a replica that fails to build starts broken — and N replicas racing on the same
  migration is worse. Schema changes belong in an explicit deploy step.

### Running as you, not as root

Containers writing through a bind mount as root leave `var/cache` and `var/log` owned by root on
the host — undeletable without `sudo`, and a constant low-grade nuisance. The dev image therefore
creates a user whose UID/GID match the host's (`--build-arg USER_ID/GROUP_ID`, supplied by the
Makefile and by `.envrc`) and runs as it. Production stays root: it has no bind mount, so nothing
it writes ever reaches the host.

The build arg alone is not enough, because it is fixed when the image is built. The `bin/`
wrappers also pass `--user "$(id -u):$(id -g)"` at call time, so they are correct even if the
image was built by someone else or on another machine.

If a root-owned file ever does appear under `var/`, something bypassed this — fix that rather than
reaching for `sudo` or `chmod 0777`, both of which only hide it.

### `bin/`

A single directory, per this project's preference — no separate `bin-docker/`. The wrappers `exec`
into the running container when the stack is up and fall back to a throwaway `run` when it is not,
so the same command works either way.

| Command | Does |
|---|---|
| `sf <cmd>` | Symfony console inside the container (`sf debug:router`) |
| `composer <cmd>` | Composer inside the container — the host needs no PHP |
| `php <cmd>` | PHP inside the container |
| `docker-bash` | A shell inside the container |

Two names are deliberate. **`sf`, not `console`** — `bin/console` is Symfony's own PHP entry point,
run *inside* the container; a host wrapper of the same name would shadow it once `bin/` is on
`PATH`. **`docker-bash`, not `bash`** — direnv would otherwise resolve `bash` to the wrapper and
recurse.

## URL layout and versioning

**No `/api` prefix.** The whole application is the API — there is no other surface to
disambiguate from — so a prefix would repeat itself on every route and buy nothing. Resources sit
at the root: `/products`, `/orders`.

**The root shows a browser the API documentation** (Swagger UI), while a client asking for JSON gets
the entrypoint document. The OpenAPI document itself is `/openapi.json`.

**Version travels in the `Accept` header**, not the path:

```bash
curl -H 'Accept: application/vnd.ajajaj.v1+json' http://localhost:19080/
```

Resource URLs therefore stay stable across versions: `/products` is still `/products` when v2
ships, and a client that pins a version does so explicitly. Omitting the header, or sending plain
`application/json`, gets the current default.

Asking for a version that does not exist is a **406**, never a silent downgrade — a client that
requested v3 must not receive v1 output and misread it as v3. Responses set `Vary: Accept` so a
cache never serves a v1 body to a client that asked for v2.

**`/health` is deliberately outside all of this.** Its consumers are infrastructure — the Docker
healthcheck, Kubernetes probes, load balancers — which cannot negotiate a media type and must not
break when the API version changes. It is unversioned, unauthenticated, and answers plain
`application/json`.

**Translation fallback is disclosed.** Locales form a tree (`sk` under `cs`, `de-AT` under `de-DE`),
and a missing translation resolves *requested → parent → default*. When a field falls back, the
response says which locale it actually came from:

```json
{ "name": "Krem kolagenowy", "_fallback": { "description": "cs" } }
```

Per field, because the name may be translated while the description is not. Every other core surveyed
falls back silently, which makes a half-translated catalogue look finished — see
[docs/product-model.md](docs/product-model.md).

**Errors are JSON**, following RFC 9457 problem details, with `Content-Type:
application/problem+json`. Symfony renders HTML errors by default, which is the wrong answer here:
a client parsing JSON would get a parse error instead of the status that tells it what went wrong,
exactly when something is already broken. Debug builds add the exception class and file; production
omits both, and reduces non-HTTP 5xx messages to a generic line so that paths, SQL and DSN
credentials cannot leak through an error body.

## Plugin architecture

Plugins must be **activatable on the fly** — enabled or disabled on a running shop without a
redeploy. That is a strong requirement and it shapes everything: no compile-time plugin
registration, no container rebuild on toggle, clean activation/deactivation lifecycle including
what happens to data a deactivated plugin owns.

Plugins extend the core through defined extension points: the domain model, the API surface, the
admin UI, checkout steps, pricing and promotion rules, payment and shipping methods, and events
throughout the order lifecycle. Everything specific to the shop is a plugin. If we cannot
express one of its requirements as a plugin, that tells us an extension point is missing — and
the fix is to add the extension point, not to special-case the core.

## Feature scope

The feature list is to be built carefully and explicitly, in three tiers:

- **Have-to** — what a shop of this kind cannot run without.
- **Should-have** — expected of any serious e-shop; their absence is felt quickly.
- **Nice-to-have** — real value, but they wait.

That list does not exist yet and this README does not invent it. It will be assembled from:

1. **An audit of the live shop and the Shoptet features it uses** — the main source for "have-to",
   with Shoptet as the example of a rich environment. Every feature in use, including the
   unglamorous ones (invoicing, feeds, EET/receipts, exports, accounting handover,
   Heureka/Zboží/Google Shopping, package tracking, e-mail templates), gets written down.
2. **Sylius**, as the reference for how an extensible PHP e-shop core is structured — its domain
   model, its plugin approach, and equally where it hurts.
3. **A deliberate survey of e-shop platforms neither of us has used.** We know Shoptet and Sylius
   well; that is precisely the risk. Two reference points make it easy to mistake "how those two
   do it" for "how it is done". Reviewing others — Shopware, Sylius' peers, Saleor, commercetools,
   Medusa, Spree — is how we find the requirements our own experience does not contain.
4. **A catalogue of what e-shops are actually used for.** The first three sources say what *this*
   shop does and what other cores *built*. This one asks what merchants ask for and do not get —
   the only one of the four that can find a seam drawn in the wrong place before we build on it.
   Its cases exist to be turned into test implementations against the core.

Those sources now exist in [docs/](docs/).
**[docs/modules-and-roadmap.md](docs/modules-and-roadmap.md)** synthesises them into the module
decomposition and the tiered feature list;
**[docs/priorities.md](docs/priorities.md)** sets the working build order.

The order optimises for the **smallest working shop**, not for matching a rich platform feature for
feature first. So the foundation is a *product* — not a catalogue, and certainly not faceted search:
a customer only needs to know the shop sells a thing. Taxonomy and search are a response to scale,
and land later even though the audit puts them in the have-to tier. Orders live outside the system
until the catalogue is real.

Read that document with its caveat intact: the **shop's admin side has not been audited**, so the
have-to tier is a lower bound and will grow. The module boundaries and phase ordering are a
proposal to argue with, not a settled scope.

## Status

**Pre-1.0: no release yet, and nothing promised to stay.** The catalogue API exists: products are read
with their variants, prices, availability and translations, filtered and paged by keyset, and
created and changed through `POST` and `PATCH`. So do login with short-lived access tokens and refresh tokens, permissions,
idempotent writes and RFC 9457 errors. It
runs on Symfony 7.4 LTS, in FrankenPHP worker mode.

Worker mode needs no runtime package: **Symfony has supported FrankenPHP worker mode natively
since 7.4**, and `runtime/frankenphp-symfony` has no Symfony 8 release, so it must not be added.

How to build on it is in [documentation/](documentation/index.md); why it is built this way is in
[docs/](docs/). What comes next is on the [project board](https://github.com/orgs/granam/projects/1).

For importing a catalogue from Shoptet, its REST API has two traps, verified against the API:
historical purchase prices are not recoverable (only the current one is stored), and quantity
discounts appear as a `priceRatio` coefficient rather than a discount line. Both matter for any
import or reconciliation.
