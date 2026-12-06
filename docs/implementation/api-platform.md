# API Platform

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing an API resource, its formats or its generated documentation.**

## API Platform: providers and DTOs, not entity-as-resource

API Platform 4 handles routing, content negotiation, serialization and OpenAPI. It does **not** drive
the model.

- **Custom state providers and DTOs for everything real** — catalogue reads, anything a shopper or an
  integration sees. Those go through our own seams (`ProductSource`, the pipeline stages), and the
  DTO is the public contract, deliberately separate from the entity.
- **Entity-as-resource only for basic admin CRUD**, where the entity shape genuinely *is* the
  contract and a hand-written DTO would be a copy of it.

API Platform's own design guide agrees: exposing Doctrine entities directly is *"generally
discouraged for large systems or non-CRUD applications where separating public and internal data
models is preferred"*.

**There is no `/api` prefix, and none for API Platform's own routes either.** This core has no API
prefix — the whole application is the API — so the catalogue lives at the root, and what is
genuinely API Platform's (`/openapi`, `/errors`, `/validation_errors`, `/.well-known`) lands there;
`config/routes/api_platform.yaml` records why. Watch for a resource that wants one of those names.
The recipe's default also registers its own `api_entrypoint` at `/`, which collided with ours; we
won only because our controller is registered later, which is luck rather than design.

**Formats: the vendor media type maps to the `json` format key**, not a key of its own. A format key
selects an encoder, and a new key without one fails the metadata build
(`OperationOffersUnencodableFormat`), as any operation without its own list inherits it. Listing
`application/vnd.ajajaj.v1+json` first makes it the default when a client expresses no
preference.

**Documentation is generated, at `/openapi`** (`/openapi.json` for the raw OpenAPI 3.1). It is
derived entirely from the DTO's constructor types — every property and its nullability, with no
annotation written by hand. That is the clearest payoff of publishing DTOs rather than entities: the
schema describes the public contract because the DTO *is* the public contract.

**A browser opening `/` is shown that documentation**, rendered by API Platform's Swagger UI. The
root is the API, so it is where a person lands. The spec is at `/openapi`, named for what it serves,
and the guides are to be the manual at `/manual` ([documentation.md](documentation.md)). How it
works, and what bites:

- `ApiEntrypointController` answers HTML when the client ranks `text/html` above any JSON type
  (a browser does; `*/*`, `application/*`, no `Accept` and a tie written JSON-first get the JSON
  entrypoint). The choice is the one `ContentNegotiationListener` made, read from
  `NEGOTIATED_MEDIA_TYPE`, never asked again.
- The route declares `text/html` with `AlsoServedMediaTypes::DEFAULT`, so both halves of
  negotiation read it: `v9+json, text/html` on `/` now answers 200 with the page, as it does on
  any route serving HTML, while a wildcard still never waives.
- The page is a sub-request to `api_platform.action.documentation` with `_route: api_doc`: the
  template links each format through the original route, and `/`'s name would build `/?_format=`.
  The controller adds `Vary: Accept`; API Platform's own `vary` list does not include it.
- `api_doc` is **redefined by name** in `config/routes/api_platform.yaml`, after the import, at
  `/openapi.{_format}`. A second route would leave Swagger UI fetching the old path, since it, the
  JSON-LD context builder and Hydra all build the URL from the name. No path option exists in
  API Platform's configuration (checked on 4.3).
- **Twig is a production dependency for this page alone.** Without it API Platform switches every
  documentation UI off and `/docs` answered HTML with a 404. ReDoc and Scalar stay disabled, so
  there is one page to keep working.

**Extending the generated docs — two mechanisms, and the choice between them matters:**

- **Per operation, via the `openapi:` argument** on `#[Get]`/`#[GetCollection]`, taking an
  `ApiPlatform\OpenApi\Model\Operation`. Use this for anything a *provider* does that the metadata
  cannot see — query parameters it reads, headers it negotiates, status codes it can raise. Import
  the OpenAPI `Operation`/`Parameter` **aliased**: `ApiPlatform\Metadata` defines classes of the same
  names, and the two mean different things (one configures the endpoint, the other describes it).
- **Globally, by decorating `api_platform.openapi.factory`.** Use this only for what an operation
  cannot express: paths API Platform cannot know about at all (a JWT refresh route, a 2FA check,
  anything served by a plain controller), or values that cannot be written as attribute arguments,
  which is why the problem schema and the declared query parameters are decorators.

  `ApiPlatform\Metadata` and `ApiPlatform\OpenApi\Model` both define `Operation` and `Parameter`,
  so both must be aliased — see "Aliased imports say which one they are" in
  [CLAUDE.md](../../CLAUDE.md).

Prefer the per-operation form. A global factory that reaches into one endpoint's documentation puts
the description a long way from the code it describes.

**Validate real responses against the published spec**, not just that paths exist.
`ApiMatchesDocumentationTest` fetches `/openapi.json` from the running API — never a checked-in copy,
which could be stale — and validates actual responses field by field with
`league/openapi-psr7-validator`.

That is a different test from asserting a path is present, and it catches a different failure: a
weaker check passes while the *schema underneath* is wrong, so a client generated from the spec
breaks and nothing notices. It found exactly that on its first run: `fallback` was published as an
array of strings while the API returns an object.

**Why the generator could not tell** — PHP's `array` is both a list and a hash map, so reflection
alone cannot distinguish `[1,2]` from `['name' => 'cs']`. The `@var array<string, string>` docblock
says which, but Symfony only reads docblocks when **both** `phpstan/phpdoc-parser` *and*
`phpdocumentor/type-resolver` are installed — one without the other silently registers no extractor.
Both are now required dependencies, and the generated schema is correct from the docblock alone.

**Clear the test cache after installing anything that changes schema generation.** The compiled
container caches which extractors exist, so a test container compiled before those two packages were
added kept publishing the old `array` schema — and the contract test failed with the misleading
`expected 'array, null', but 'array' given` long after the code was correct. Run `make clean-cache`,
which also removes `build/` (where `APP_BUILD_DIR` puts the compiled container), not just
`cache:clear`, which does not always evict a container compiled against a different
dependency set.

No `#[ApiProperty(openapiContext: ...)]` override is needed for this: the generated 3.1 schema is
correct and `league/openapi-psr7-validator` reads it fine. An earlier note here claimed that
validator could not handle `type: ["object","null"]` — that was wrong, and the stale cache was the
whole cause.

Documentation is generated, so it *looks* maintained even when it has stopped matching the code.
That happened three times here: `/docs.json` became unreachable when the formats were narrowed, the
provider's parameters went undocumented, and the `fallback` schema was wrong from the start.

`docs_formats` is a **separate list** from `formats`. Narrowing the resource formats silently made
the documentation unreachable once (`Format "json" is not supported`), so both are named explicitly
and a test asserts `/openapi.json` still describes the catalogue.

**Defaults that encode decisions taken elsewhere:** `pagination_partial: true` (no `COUNT(*)` unless
asked — see `docs/core-code-study.md`), and `Accept-Language` in the cache `vary`, without which a
Polish client can be served a Czech-filled cache entry.

**A total never travels without `totalIsExact`.** The two members appear and vanish together: ask
for no count and neither is published, ask for one and the flag says whether the number is precise
or a lower bound. It is `true` in every response today — `countMode=estimate` runs a real `COUNT`,
because at this catalogue's size a `reltuples` probe would be less accurate for no gain — and it
ships anyway, because *that* is the cheap moment. Once clients read `total` as a plain number,
telling them it might be a floor is a change of meaning they cannot detect.

A flag beside the number, not an object around it. Elasticsearch's `{value, relation}` is more
honest and makes every client unwrap a total forever, including the exact case where the relation
says nothing; Algolia's `exhaustive` booleans are this shape. Both vendors default to *not* counting
exactly, on pure compute grounds — approximation is normal operation, not a degraded edge case, and
a contract that cannot express it forces the engine to be slow or the API to lie.

**Branch on the flag, never on the mode requested.** `estimate` answers precisely today; a source
reading a capped search-engine count would not. Which is also why the precision is reported by
`ProductSource` rather than inferred by the provider: only the implementation that produced the
number knows how good it is. No published study measures whether exactness affects shoppers at all
(a verified null, searched twice — see [docs/core-code-study.md](../core-code-study.md)), so this
is an engineering choice, and the flag is what keeps it from masquerading as a user-facing guarantee.
