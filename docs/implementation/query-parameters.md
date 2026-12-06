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
and 200s in production means developing against one contract and deploying another. That holds
for every name PHP kept. A name PHP dropped (an empty one, or one nested too deep) is found only
by the parsing-loss check, which production leaves off by default
([below](#input-php-drops-before-the-api-sees-it)).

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

## Input PHP drops before the API sees it

PHP parses the query string before any code here runs, and it throws two kinds of input away
without a trace in `$request->query`: **all but the last value of a repeated key**
(`?limit=5&limit=1` arrives as `limit=1`), and **a parameter nested deeper than
`max_input_nesting_level`** (64 by default; at 65 PHP deletes the whole parameter, values sent
under the same name before it included). Both answered 200, about a narrower question than the
client asked — the failure refusing unknown names exists to prevent, arriving one layer lower.
`?availability=a&availability=b` is the OpenAPI default spelling of a multi-value parameter
(`style: form, explode: true`), so a client not built from these docs is likely to send it.

**`ParsingLosses` reads the raw query string, and only for this.** `getQueryString()` cannot be
used: Symfony normalises it by parsing it, which collapses a repeated key too. The server bag's
`QUERY_STRING` is what the SAPI received (checked with curl against FrankenPHP). Each
`&`-separated pair goes through `parse_str()` on its own, so decoding and name mangling are PHP's
own rather than a second parser's, and the result is compared with the parsed query: a pair that
parses to nothing was dropped, and a name whose pairs carried more values than the parsed query
holds was overwritten. A key is reported as PHP reads its name (cut at a NUL byte, trimmed,
mangled). In a key that is not valid UTF-8, which a JSON body cannot carry, the invalid bytes and
any `%` are percent-encoded, so a valid key holding a literal `%FF` is published like the byte it
spells; the two are still two problems.

The comparison runs only when parsing the raw string gives exactly the query bag. A request
duplicated with a query of its own keeps its parent's `QUERY_STRING`, and comparing the two would
refuse input nobody sent. **The test client is such a request for a URI with an HTML entity in it**
(`&amp;`): `Request::create()` decodes entities for the query bag only, so a functional test must
not use one to exercise this check. With `display_errors` off, as in production, `parse_str()`
warns about every key nested too deep (with it on, as in the dev container, it does not), so the
class parses with that warning silenced, adding none of its own. It cannot prevent API Platform's
`RequestParser`, which parses the query unsilenced first: with a debug error handler and
`display_errors` off, such a key still answers 500 before either provider runs
([Issue #124](https://github.com/granam/ajajaj/issues/124)).

It lives beside the shape check and is called by **both providers**, not in a `kernel.request`
listener. The remedy needs the operation's accepted spelling, which is the registry's per-operation
answer, and the problem has to join the providers' collected problems (an unknown name still
travels with it) rather than end the request on its own.

**It is on in dev and test, off in production, and `AJAJAJ_REFUSE_QUERY_PARSING_LOSSES` decides
it everywhere** (`config/packages/query_parsing_losses.yaml`), by the same mechanism as the page
membership guard ([pipeline-hooks.md](../pipeline-hooks.md)). Left unset, production answers as
it did before the check existed, about what PHP kept: a repeated key about its last value, a name
with a key nested too deep as if none of its pairs up to that key had been sent, a value with no
name as if it were absent, and a wrong spelling hidden by another value of the same name (it
overwrote, or was overwritten, and what PHP kept looks well-shaped) about the value PHP kept. The shape and unknown-name checks still run on what PHP kept. `=1`
turns it on in production. The problem types stay published either way, and their descriptions
say the check may be off.

This is the split the unknown-name check refuses to make ("a request that 400s in dev and 200s in
production"), taken knowingly: a client is meant to meet these mistakes while it is being written
against a dev instance, and a production read pays for no second parse of its query. A client that
first sends a repeated key in production is answered about the value PHP kept. The rest of this
section describes the check while it is on.

**One new problem type, not two.** The issue that raised this asked whether a repeated key and an
over-deep parameter want one type or two, by the usual test: does the remedy differ?

- A **repeated key in the accepted spelling** (`limit=5&limit=1`) is `query-parameter-repeated`.
  There is no spelling to correct it to; the client sent two answers to one question and has to
  pick one, which no other type says.
- A repeat where **one of the spellings is wrong** — `availability=a&availability=b`,
  `availability=b&availability[]=a`, `limit[]=5&limit=1`, or an explicit index colliding with a
  `[]` member (`availability[]=a&availability[0]=b`) — is `query-parameter-has-wrong-shape`,
  naming that spelling. The remedy is the accepted spelling, which is that type's remedy, and the
  answer no longer depends on which order PHP's last-wins merge happened to keep a well-shaped
  value in.
- A **parameter nested too deep** is refused as the key it is: a wrong shape for a declared
  name, `query-parameter-unknown` for any other, with the deep key in `given.parameter`, unless
  the unknown-name check already names a value PHP kept. Answering depth 65 as nothing at all
  would make the API's answer depend on a PHP setting.
- A **value with no readable name** (`?=in_stock`, `?[x]=1`), which PHP also drops, is an unknown
  parameter under the key as sent, `""` included.

A lost value blocks the value checks, like a wrong shape does: each of them reads what PHP kept, so
a problem built from it would describe input nobody sent. A lost *name* nobody declared is an
unknown name, travels with the value failures and keeps the currency 406 from answering first,
like any other. A repeated unknown name is reported once, as unknown.

**Deliberately not covered:**

- **`max_input_vars`** (1000 pairs by default). Past it PHP truncates the query, and in dev the
  request answers 500 from API Platform's `RequestParser` before any provider runs, with PHP's
  warning printed as HTML into the body as well. That is a separate failure with its own fix.
  `RawQueryParsingLosses` judges the first `max_input_vars` non-empty pairs, which is what PHP
  reads (empty `&&` tokens do not count), so a repeat among them is still refused where the
  warning is only logged (no debug, the check switched on); what lies past them is not judged.
  Followed up in [Issue #124](https://github.com/granam/ajajaj/issues/124).
- **What else a name lost around a key nested too deep.** PHP deletes the whole variable at
  that key and rebuilds it from the pairs after it, so the deep key is that name's problem, and
  a repeat or a wrong spelling among its other pairs is refused once the deep key is gone. What
  PHP kept is still checked for its shape. Naming both at once was tried, and each way of
  splitting the pairs at the deep key misnamed or double-counted some other layout.
- **Which wrongly spelled key overwrote.** The problem names the first key not in the accepted
  spelling, which is not always the key that overwrote: in
  `availability[0]=a&availability[]=b&availability[]=c&availability[1]=d`, `[1]` overwrote `b`
  and the problem names `[0]`. Either way the remedy is the accepted spelling; finding the exact
  key re-parses the query per pair.
- **Name mangling.** PHP turns `.` and a space in a name into `_`, and an unclosed `[` too.
  `?count.Mode=exact` is refused as unknown, but as `count_Mode`, a name the client never wrote.
  Still refused, so not silent; the spelling is PHP's.
- **`arg_separator.input`** is assumed to be `&`, PHP's default. A deployment changing it must
  change the split in `RawQueryParsingLosses` too.
- A request whose query bag did not come from its `QUERY_STRING` (none at all, or a duplicate
  with a new query) is judged by the parsed query alone, as before.
- **Invalid UTF-8 elsewhere in a problem** still answers 500 (`?countMode=%FF`, `?%FF=1`): the
  existing checks publish PHP's parsed name or value as given. That predates this check and wants
  one fix where problems are rendered, not one per check.

**Name a parameter for what it takes, not for what it concerns.** `?count=exact` read as
though `count` wanted a number — it is the shape most APIs give it. The mode is the value, so
`countMode` is the name, matching `CountMode` and `Criteria::countMode()` internally. Query
parameter names are case-sensitive per RFC 3986 (unlike headers), so a casing slip yields a
*different valid parameter* rather than an obvious error — one more reason the convention has
to be uniform rather than remembered per endpoint.
