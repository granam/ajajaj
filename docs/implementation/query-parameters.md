# Published names and query parameters

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing a query parameter or a response member name.**

## Published names: one vocabulary for query parameters and response members

**Query parameters and response members share a single convention — camelCase — and headers
follow HTTP's own.** `?countMode=exact` answers with `"totalIsExact": true`; `Accept-Language`
stays kebab-case because that is what RFC 9110 made of header names.

Nothing in any specification prescribes a casing style for query parameters. RFC 3986 defines
the query as a bare character grammar with no key/value structure at all, and hyphen,
underscore and both letter cases are equally legal and equally free of percent-encoding. So
this is a consistency decision, and only the *unification* part is evidence-backed: Zalando's
guidelines — the one published guide with a fully verified position — mandate one convention
across query parameters and JSON members, the rule's body being nothing but a cross-reference
to its property-naming rule, while giving paths and headers their own. Their own rationale
concedes no industry standard exists.

camelCase rather than snake_case is forced here rather than chosen: response member names are
derived from PHP constructor parameters by reflection, so they are camelCase by construction.
Picking snake_case for parameters would mean maintaining a second convention the serializer
fights, for a preference no source can justify.

**An unknown parameter name is refused, in every mode.** Unknown *values* were already
refused; unknown *names* were silently ignored, so `?limitt=5` returned the default page size
and `?countmode=exact` a page with no total — both with a 200, both looking like the API had
answered the question. That is the same failure `CriteriaFieldUnknown` exists to prevent for
filter fields, and casing makes it sharper: names are case-sensitive, so a slip is a
*different valid parameter* rather than an obvious error.

Not debug-only, for the reason debug is additive everywhere else: a request that 400s in dev
and 200s in production means developing against one contract and deploying another.

Each endpoint publishes its own accepted set in `expected.allowed`, so a client correcting a
typo is not offered names another endpoint takes. **That set is the union of what every
module declared** — a module implements `DeclaresQueryParameters`, `_instanceof` tags it, and
`QueryParameterRegistry` answers both providers with the union for that operation. The same
shape as `DocumentsProblemType` and `DeclaresCodeSequences`, and additive, so a module adding
one breaks nothing.

It replaced a constant on each provider. That constant was complete *by construction* —
`PipelineContext` carries criteria, locale and currency, so a hook cannot read the request at
all — and the pipeline exists to make that false: a Resolve-stage hook narrowing the catalogue
for a customer group is the documented use case, and it met an allow-list it could not reach
from outside `Ajajaj\Catalogue`.

**One declaration, three effects**, which is the property worth protecting: the name enters
the accepted set, the published OpenAPI operation, and what its module may read back. The
accepted names and the `parameters:` list inside `#[ApiResource]` were previously two
hand-kept copies that agreed only because one person edited both — and they fail in opposite
directions, one refusing a parameter before it can be read, the other accepting one nothing
documents. **The catalogue declares through the same interface a plugin would**, rather than
keeping its constants and offering declaration only to everyone else: a mechanism core exempts
itself from is one nobody exercises.

Two consequences that are easy to get wrong. **The OpenAPI half must be a factory decorator**,
never the attribute — attribute arguments must be constant expressions, so a set collected
from tagged services cannot be written into `#[ApiResource]` at all, the same constraint that
makes `ProblemSchemaOpenApiFactory` a decorator. And **a declaration names its operation**,
because the same name means different things per route and most mean nothing on more than one:
`limit` on a single product would send a client correcting a typo towards a name that endpoint
also refuses.

**A collision fails the container build, not the request.** Two modules declaring one name on
one operation throws from `QueryParameterRegistryPass` at compile time. Resolved by renaming,
deliberately rather than by precedence: last-wins would make a parameter's meaning depend on
service registration order, and first-wins would ignore a plugin's declaration while still
accepting the name, so the plugin's own reads would return another module's value. Both turn a
visible build failure into a wrong answer at runtime.

A wildcard prefix was considered and refused: an API that accepts input it cannot describe has
stopped being able to publish its own contract. The union keeps that closed — a name nobody
declared is still refused, which is the property that made refusing unknown names worth doing.

**Headers are outside this mechanism.** `Accept-Language` is negotiated, not declared, and
stays written by hand on the operation; a plugin wanting a header has the same problem and
does not yet have this answer.

**Where a declared value arrives is not settled**, deliberately. Today a declaration makes a
name acceptable and documented; reading it back needs either a map on `PipelineContext` —
which widens the one object every hook touches — or a narrow accessor returning only what the
asking module declared, so one plugin cannot read another's input. The second is more work and
keeps the seam honest. Settle it against a real consumer rather than in the abstract.

**Name a parameter for what it takes, not for what it concerns.** `?count=exact` read as
though `count` wanted a number — it is the shape most APIs give it. The mode is the value, so
`countMode` is the name, matching `CountMode` and `Criteria::countMode()` internally. Query
parameter names are case-sensitive per RFC 3986 (unlike headers), so a casing slip yields a
*different valid parameter* rather than an obvious error — one more reason the convention has
to be uniform rather than remembered per endpoint.
