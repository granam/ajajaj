# Content negotiation

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing `Accept` handling, API versioning or a negotiation listener.**

## Content negotiation

**Content negotiation happens in a `kernel.request` listener, for every route at once.**
`ContentNegotiationListener` asks two questions before anything else can answer: is this a
version we implement, and is this a media type we can produce. Both were previously answered
per-route and disagreed. `ApiVersionNegotiator` had exactly one consumer — the entrypoint
controller — while the catalogue routes are API Platform operations whose own negotiation runs
first inside `ContentNegotiationProvider`; so an unknown version got its own problem type on
`/` and a bare `not-acceptable` with empty `metadata` on `/products`. Both were 406, which is why the divergence was invisible to a client branching on
`status` — but this API tells clients to branch on `type`, and there the same request got two
unrelated answers, with the supported media types reaching the client only through `detail`,
prose RFC 9457 forbids parsing. The entrypoint had the mirror-image bug: it negotiated no
format at all and answered `Accept: text/csv` with 200 and a JSON body.

Negotiating in a listener rather than translating the framework's `NotAcceptableHttpException`
afterwards is what makes the answer uniform for routes that do not exist yet — an endpoint
added tomorrow inherits it without its author knowing the class exists. Translation would also
have to infer from a message whether a given 406 was about a version or a format.

**Version is asked before format, and the order carries meaning.** A client naming
`application/vnd.ajajaj.v9+json` has also named a media type this API cannot serve, so format
negotiation alone would refuse it as an unsupported *format* — true and useless, since the
remedy is to name a version that exists and a list of media types does not say that. Asking the
narrower question first is what lets each failure describe itself, and the two are separate
published types (`api-version-not-supported`, `api-format-not-supported`) because their remedies
differ.

**Version is asked on every route; format only where nothing else asks it.** This asymmetry is
the part that is easy to get wrong, and getting it wrong breaks the API in a way tests over the
catalogue alone do not see. *Which* media types are acceptable differs per route family — a
resource negotiates against `formats`, the documentation against `docs_formats`, an error
against `error_formats`. A listener imposing the resource list on every route therefore refuses
the API's own documentation (`text/html` on `/openapi`) and its own error type
(`application/problem+json`), which is worse than the inconsistency it set out to fix. So API
Platform keeps deciding format on its own routes, and `UnsupportedFormatExceptionListener`
translates its bare `NotAcceptableHttpException` into `api-format-not-supported` afterwards — the
decision stays where the knowledge is, and only the vocabulary is ours. That listener must
exclude anything already implementing `ProvidesApiProblem`: `ApiVersionNotSupported` extends the
same framework class, so a check for `NotAcceptableHttpException` alone rewrites a version
problem into a format one and undoes the whole distinction.

Version is different, and *is* asked everywhere: no framework negotiates it, and answering it
uniformly is the entire point.

**A route outside the versioned surface says so on itself**, via
`defaults: [UnversionedRoute::DEFAULT => true]`. `/health` is the case: its consumers are Docker
healthchecks and Kubernetes probes, which cannot negotiate and must not start failing because
the API gained a version — a probe sending `Accept: text/csv` would otherwise get a 406 and mark
the container unhealthy. Declared on the route rather than listed inside the listener, so the
exemption cannot outlive a rename.

**`Accept` is parsed once, in `AcceptHeader`, because both negotiators got it wrong differently.**
It is a list of *alternatives*, so a client offering a version we lack alongside one we have is
asking for something we can serve; matching the raw header with a regex saw only the first
vendor type and decided the outcome by the order the client happened to write them in. And
RFC 9110 §12.5.1 makes `q=0` an explicit rejection, which `willdurand/negotiation` reads as the
weakest preference — so `application/json;q=0, text/csv` was answered with JSON and a 200, a
body the client had said it would not take. Symfony's `getAcceptableContentTypes()` does the
q-value sorting but **does not strip media-range parameters**, so `*/*; charset=utf-8` (what
PhpStorm sends) comes back with the parameter attached and matches nothing; stripping happens
here too, once, rather than as a wildcard retry in each caller.

**Only a type the route can serve waives a version the client named, and a wildcard never
does.** A version we do not implement is a 406 rather than a silent downgrade — but a
non-vendor type listed beside it used to waive that, whatever the type was, so a trailing
`*/*` answered `application/vnd.ajajaj.v9+json, */*` with 200 and v1 output, as did
`v9+json, text/html;q=0.9, */*;q=0.8` — the header a browser sends. Since curl, Postman,
Guzzle, `requests` and every browser append a wildcard unless told otherwise, the guarantee
held for a hand-written header and lapsed for very nearly every real client.

Three acts the header spells alike. `application/json` on a resource route is a media type the
client typed and we serve, so listing it beside v9 genuinely offers an alternative — that case
still answers 200, and must. `*/*` is boilerplate the library wrote, so reading it as consent
to any version reads consent from a default nobody chose. `text/html` on a JSON route is
neither: a type that route cannot answer with cannot be the alternative that makes the request
serveable. Only the first waives.

A wildcard alone is unaffected and still gets the default — it stops *suppressing* an
unsupported version, it does not become one. Which also makes ordering irrelevant, as the
negotiator's docblock already argued it should be: before this, `*/*, …v1+json` and
`…v1+json, */*` both answered 200, but only the second had looked at the version at all.

**Which list decides that is per route, so the listener supplies it and the negotiator holds
none — and it is read from the matched operation, never inferred.** An operation's
`outputFormats` is the list API Platform will itself negotiate against, so asking it is not a
second opinion but the same one, before the fact. `formats` remains the fallback: for our own
controllers, which nothing else negotiates for, and for an operation declaring no formats of
its own. Only the documentation is left open, being the one route that both negotiates its own
format and refuses what it cannot serve.

**One of our own routes may serve more than `formats`, and says so on itself**, with
`defaults: [AlsoServedMediaTypes::DEFAULT => [...]]`, like `UnversionedRoute`. The root declares
`text/html`, the API documentation it shows a browser. The listener appends the declared types
to `formats` and hands that one list to both halves, so `v9+json, text/html` waives the version on
`/` exactly as it does on `/errors/{status}`, and the format check cannot disagree with the
waiver while the route produces every version. It does not know a narrower set: with v2 refused
on `/`, `v2+json, text/html` would waive v2 by HTML and then answer v1 JSON. Take the refused
versions' types out of the list before the first such declaration on a route serving HTML.
`ApiFormatNegotiator` holds no list of its own: it is given the route's, and reports the
type it chose in the `NEGOTIATED_MEDIA_TYPE` request attribute, so the controller does not ask
again. Two traps came with it:

- **A wildcard must not bring back a type the same header refused.** Before the root served
  HTML, `text/*, text/html;q=0` could only be refused; once a `text/` type was served, the
  wildcard matched it and answered with the page the client had excluded. A wildcard is matched
  only against served types the header did not reject with `q=0`, by name or by its `type/*` range
  (`application/*;q=0`). This decides between HTML and JSON; the JSON entrypoint still answers in
  its version's vendor type whichever JSON type was negotiated, as it always has.
- **The HTML is a sub-request to API Platform's documentation action, whose `Accept` is set to
  `text/html`.** The action negotiates again through willdurand/negotiation, which reads a
  media-range parameter as a constraint: `text/html;charset=utf-8, application/json` answered
  406 with `expected.allowed: ["text/html"]`, and with a named v9 the *format* problem replaced
  the version one.

**Deferring is only safe where something downstream actually refuses**, and two routes look as
though they qualify without doing so. `ContentNegotiationProvider` passes
`$throw = !$isErrorOperation`, so an error operation *never* refuses an unacceptable type: it
falls through to the first of its own formats, deliberately, so that an error can always render
something. And `NotExposedAction` throws before negotiating at all. Leaving either question open
meant nothing ever asked it — `image/png` waived an explicitly named unsupported version on
`/.well-known/genid/{id}`. Having a format list of one's own is not the test; refusing is.

Four drafts got the split wrong, each in a way the last did not, which is why the list is now
read rather than derived. The first held `formats` inside `ApiVersionNegotiator` — which runs on
*every* route — so `/docs` refused `v9+json, application/vnd.openapi+json`, a type it serves, as
an unsupported *version*. The second inferred the list from which `_api_*` attributes a route
carried and refused `/errors/{status}` for `application/problem+json` — the path this API's own
`type` URIs point at. The third deferred to the error routes' own negotiation, which provably
never fires, so `image/png` waived an unsupported version there. The fourth read the global
`error_formats` parameter, which is narrower than what the `Error` resource declares on its own
operations, and so refused `text/html`, `application/xml` and `text/xml` there.

Every one was an inference about the route, and each was wrong about a different family. That
is the coupling the paragraphs below and `UnsupportedFormatExceptionListener` warn against,
reappearing one layer up: whatever answers a format question for all routes at once gets some
family wrong.

**A declared format is not necessarily one this deployment can produce**, so the metadata itself
is checked: `EncodableFormatsResourceMetadataCollectionFactory` asks the serializer whether each
declared **output** format can be encoded, never a list kept beside it, for the same reason
the listener reads `api_platform.formats` rather than a copy: a second list disagrees
with reality the first time either changes, silently in both directions.

- **API Platform's error operations are narrowed.** The `Error` resource declares `jsonld` and
  `jsonapi`; this project registers an encoder for neither, having dropped the hypermedia formats
  deliberately. Taken at face value they waived a named version and then 500ed on the way out,
  and with no version named API Platform's own negotiation picked them: `Accept: application/*`
  on `/errors/{status}` matched `application/vnd.api+json` first (the earliest `application/`
  type the operation lists) and answered 500.
- **Any other operation offering such a format, declared or inherited, fails the metadata build**
  (`OperationOffersUnencodableFormat`). Stripping the format would silently answer 406, or fall
  back to a format nobody declared when it was the only one; keeping it would 500 when
  negotiated. The cost is an operation writing its own `Response` in a format no encoder handles
  (a PDF download): it registers an encoder, or, once a real one exists, an opt-in in
  `extraProperties` goes here.
- **`html` counts as encodable**, as it already did in the listener before: API Platform renders
  it without the serializer, `ErrorProvider` writing the `/errors/{status}` page itself.
- **An empty list stays empty**, as before: API Platform cannot answer from one either way.

What it leaves alone:

- input formats: `mergepatch` has no decoder on purpose, since writes read the body themselves;
- GraphQL and MCP operations: none are enabled;
- the resource-level list of a resource that is not an error resource: nothing reads it once the
  formats factory has filled the operations in;
- an error resource's list holding a bare format name, which only that factory resolves.

Narrowing the metadata rather than filtering in the listener puts the knowledge in one place:
the listener, API Platform's `ContentNegotiationProvider` and the route all see the same list.
An error operation left with no format gets `null`, so API Platform falls back to
`error_formats`; `[]` would leave it nothing to answer with. That changes which operation
`ErrorListener` can pick by format key, harmless while `error_formats` is `jsonproblem` alone.
No request reaches such an operation today: the hydra and jsonapi error
operations share the `_api_errors` route, and the validation ones' routes are shadowed by
`api_validation_errors`, which is loaded first. Our listener would fall back to `formats` for
one, not `error_formats`; the resource list is the safer of the two.

The decorator wraps API Platform's formats factory **by its service id**, because that factory
fills the declared lists in, and the metadata cache outside both keeps the work to once per
resource. Decorating the chain's head with the default priority 0 gives the same result today,
but only because nothing between the formats factory's 200 and the cache's -10 touches output
formats. Naming the factory states the dependency, at the price of coupling to a vendor service
id, which fails the container build loudly if it is ever renamed.

An error operation still never refuses a type, so `Accept: application/ld+json` there is now
answered with the operation's first format, `text/html`, as `text/csv` already was.

**Both halves are gated on the same flag, and that is load-bearing.** The waiver and the format
negotiation below it were once decided on different signals — one on the route's attributes,
the other on its controller — and `/validation_errors/{id}` fell between them, answering with
the unsupported-format problem where every other route answered with the unsupported-version
one, for the identical header. Both are 406, so nothing branching on `status` would have noticed; this API
tells clients to branch on `type`, which is exactly what diverged.

**The supported media types come from the `api_platform.formats` container parameter**, never a
second copy. The list is decided in `config/packages/api_platform.yaml`; a copy would disagree
with it the first time either was edited, and the API would publish a set of types it does not
serve. Note this is *only* the resource list — `docs_formats` and `error_formats` are separate
parameters, which is exactly why the listener must not refuse a format with it on a route
carrying `_api_resource_class` or `_api_respond`.

These three (`api-format-not-supported`, `api-version-not-supported`, `api-version-not-available`)
are documented in `Ajajaj\Api\Problem` rather than by a module — versioning and representation are the API's
own concern and `Accept` is HTTP's word, so documenting them there names no domain concept and
leaves `ProblemSchema` free of one, which is the property that rule protects.

## Which versions an endpoint can produce

`ApiVersion` answers *"is this a version we know the name of"*. `ApiVersionSupport` answers *"can
the code behind this endpoint still produce it"*. Today the two coincide, because there is one
version. Once there are more, a client pinned to a version the endpoint no longer renders would get
the newer body labelled with the version it asked for, unless something refuses it.

**A module declares, per operation, the versions its code can produce** (`DeclaresApiVersions`,
tagged by `_instanceof`). **An operation serves the intersection of every declaration naming it.**
Taking the union would let one module promise a version another cannot render. Core declares
through the same interface: `EntrypointApiVersions` for `/`, `CatalogueApiVersions` for the four
product operations.

- **The key is the route name**, because that is what every route has at `kernel.request`. For an
  API Platform operation it is the operation name. `ProductResource` names its operations
  explicitly (`ProductResource::COLLECTION_OPERATION`, …), using the same strings API Platform used
  to derive, because the published `operationId` is derived from the name. `OperationName`, the query
  parameters' key, was not reused. It is a URI template, so it merges GET with POST and GET with
  PATCH, and it has no case for `/`.
- **An operation nobody declared produces every version core knows**: `/openapi`,
  `/errors/{status}`, `/validation_errors/{id}`. Core is always a participant, and its set is
  `ApiVersion::cases()`.
- **Every operation's set must include `ApiVersion::default()`**, because that is what a client
  naming no version gets. An operation whose declarations leave it without the default, an empty
  intersection included, fails the container build. `ApiVersionSupportPass` builds the
  intersection while compiling, and `OperationVersionsDisagree` names every participant. To retire
  the default, move the default first.
- **A declaration naming no route fails too**, in `VersionDeclarationRoutesCacheWarmer`. Routes are
  loaded only after the container is built, so this cannot be a compiler pass. The warmer is not
  optional. It reliably fails `cache:warmup`, which the image build and `make ci` run, and its own
  test. On a dev boot it fails only the first request, because Symfony saves the container before
  running warmers, so the next request loads it without running them again.
- **Refusal:** a version core does not know is `api-version-not-supported`. A version core knows
  but this endpoint cannot produce is `api-version-not-available`. Both are 406 and both list the
  endpoint's set in `expected.allowed`. They are separate types because the corrections differ:
  the second version exists and may still be served elsewhere. A refused version counts as named,
  so a later alternative in the header still decides. The first refused one is reported.
- **`supportedVersions` at `/` is the set every endpoint produces**: the versions a client can pin
  to everywhere. The member's shape is unchanged.

### How a shop narrows or widens an endpoint's versions

- **To narrow, add a declaration.** A shop whose own presenter cannot render a version declares
  the operations it replaced (`ProductResource::ITEM_OPERATION`, …) with what it can render. The
  intersection does the rest, and the module's class stays untouched.
- **To widen, extend the module's declaration.** Another declaration cannot widen an
  intersection. Subclass it (`CatalogueApiVersions`), override `producibleVersions()`, and point
  its service id (`ajajaj.catalogue.api_versions`) at the subclass. The pass builds whatever class
  that id names. Only a version `ApiVersion` already has can be added, and the promise is honest
  only if the shop also replaced everything behind those operations that renders it.
- **Do not decorate a declaration.** A decorator needs the inner service as a constructor
  argument. Tagged, it fails the build, because the pass builds every declaration with
  `new $class()`. Untagged, the build checks the original class while the runtime uses the
  decorator, so a decorator dropping the default version fails the first request instead of the
  build.
- **Keep the tag.** `_instanceof` tags only services defined in core's own `services.yaml`, so a
  declaration registered in a shop's file needs `ajajaj.api.version_declaration` by hand
  ([Issue #131](https://github.com/granam/ajajaj/issues/131)). A redefined
  `ajajaj.catalogue.api_versions` without it removes the catalogue's declaration, and the product
  operations then accept every version.

### What is not settled, and why

- **Nothing honours the negotiated version while serializing yet.** A declaration is a promise
  the module keeps by hand. The negotiated version reaches only the entrypoint's body. While there
  is one version and one serialization path, any code that branched on it would have nothing to
  choose between. Settle where it is honoured (most likely the presenters) against a real second
  version.
- **Withdrawal (410)** is deferred until a version is actually withdrawn. A known version outside
  an endpoint's set may never have been offered there (an endpoint added later, or one a plugin
  narrowed), so "gone" would misdescribe most cases.
- **A plugin that narrows an operation also narrows `supportedVersions` at `/`.** That is visible
  in the published list, and no build warning is raised. It is the operator's choice.
- **The intersection is per operation, not per response.** Only modules that declare take part. A
  pipeline hook that reshapes a response declares for the operations it touches, like any other
  participant.
- **The participants are known only as far as they declare**, and nothing checks that a module
  touching an operation declared for it. That cannot be checked until something branches on the
  version.

With one version, the intersection is tested only at that granularity: a declaration of no version
leaves an operation nothing to produce. The narrowing between real versions is first exercised when
v2 exists.
