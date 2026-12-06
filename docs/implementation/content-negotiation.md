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
the API's own documentation (`text/html` on `/docs`) and its own error type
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
is narrowed: `EncodableFormatsResourceMetadataCollectionFactory` strips from every resource and
operation each output format the serializer cannot encode, asking the serializer itself, never a
list kept beside it, for the same reason `ApiFormatNegotiator` reads `api_platform.formats`
rather than a copy: a second list disagrees with reality the first time either changes, silently
in both directions. The `Error` resource declares `jsonld` and `jsonapi`; this project registers
an encoder for neither, having dropped the hypermedia formats deliberately. Taken at face value
they waived a named version and then 500ed on the way out, and with no version named API
Platform's own negotiation picked them: `Accept: application/*` on `/errors/{status}` matched
`jsonld` first and answered 500. `html` is the one exception, kept without an encoder because
an error route renders it through Symfony's error renderer (a real page, verified).

Narrowing the metadata rather than filtering in the listener puts the knowledge in one place:
the listener, API Platform's `ContentNegotiationProvider` and the route all see the same list.
An operation left with no format gets `null`, so API Platform falls back to the configured
`formats` or `error_formats`; `[]` would leave it nothing to answer with. The decorator wraps
API Platform's formats factory **by its service id**, because that factory fills the declared
lists in, and the metadata cache outside both keeps the work to once per resource. Decorating
the chain's head would need a `decoration_priority` guessed against API Platform's own numbers,
and the relative ordering of `OrderedDecoratorPass` has no anchor for a vendor decorator.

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

These two are the only problem types core itself raises, and the only ones documented in
`Ajajaj\Api\Problem` rather than by their module — versioning and representation are the API's
own concern and `Accept` is HTTP's word, so documenting them there names no domain concept and
leaves `ProblemSchema` free of one, which is the property that rule protects.
