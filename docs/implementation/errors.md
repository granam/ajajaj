# Errors

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing an exception that reaches a client, or the problem schema.**

## Errors: RFC 9457, a problem plus its `metadata`

Every error is a problem details body. Four standard members, plus **`metadata`** carrying
whatever that problem type publishes:

```json
{
  "type": "/errors/sort-field-unknown",
  "title": "Sort field unknown",
  "status": 400,
  "detail": "Cannot sort products by \"price\". Available: code, createdAt.",
  "metadata": {
    "given": { "parameter": "sort", "value": "price" },
    "expected": { "allowed": ["code", "createdAt"] }
  }
}
```

**`metadata` names its two halves.** `given` is where the offending input came from and what
it was; `expected` is what would have been accepted. Flat, a reader had to know each member
name to know its role — `parameter`, `value`, `allowed` and `minimum` sat side by side saying
nothing about which described the request and which the rule. The location key inside `given`
names its *kind* — `parameter`, `header`, or `pointer` for a request body field — so a
client can tell a query parameter from a body field without guessing, which is the same
distinction the research found every vendor blurs. Data that is neither input nor rule — a
product's `code`, which identifies what was looked for rather than a value that failed —
stays outside both halves.

**`type` is the contract; `detail` is prose.** A client branches on the type URI and never
string-matches the message, which is free to be reworded.

**The published names are written apart from the code that raises them.** An exception implements
`ProvidesApiProblem` and gives its problem's status and `metadata`. The `type` slug and `title`
are in its module's map, an implementation of `DeclaresProblemTypes` such as
`CatalogueProblemTypes`, keyed by `::class`. A rename carries the key along and leaves the strings,
so only an edit of the strings changes what a client reads there. (The debug-only `exception`
member does name the class.) While each exception wrote its own two strings, a naming rule tied
them to the class name, and so every rename became a change of the API.

The map replaces a decision against any table, made because a table goes stale the first time
someone adds an exception and forgets the entry. That cannot pass unnoticed here:

- `PublishedProblemTypesTest` fails for an exception in `src/` without its own entry, and pins the
  list of published types and titles. Which error publishes which of them is held by the tests of
  the endpoints, `ErrorContractTest` first among them.
- The container fails to build over an entry for a class that is gone or cannot be published, one
  exception declared by two modules, or one slug declared for two. The same key twice in one map
  never reaches it, since PHP keeps the last; PHPStan refuses that.
- At runtime an exception without an entry takes its nearest declared parent's type, so a shop's
  subclass of ours is published as its parent. One that writes its own `apiProblem()` must leave
  `type` and `title` out of it.
- An exception with no declared parent either, which only code outside `src/` can ship, is
  published with a type made from its status, and logged as an error. The renderer runs inside
  `kernel.exception`, where throwing would replace the client's error with one of its own.

A plugin that raises its own problem declares it in its own `DeclaresProblemTypes`, tagged
`ajajaj.api.problem_type_declaration`.

**Domain data goes in `metadata`, never at the top level.** RFC 9457's own examples put
extensions beside `status` (`balance`, `accounts`), and we deliberately do not: a product's
`code` sitting next to an HTTP `status` reads as a response code. Nesting also makes
collision with a standard member impossible by construction.

**Qualify an ambiguous name by nesting an object, not by decorating the name.** A bare `code`
is ambiguous, so it becomes `product: { code: "9999" }` — not `productCode`, and not
`product.code` as a flat key. Three reasons, in order of weight: a real object gives a path
that works in every client (`metadata.product.code`), while a dotted key is
bracket-access-only forever and *looks* like a nesting that is not there; `metadata` already
contains genuine objects (`given`, `expected`), so a punctuated key sits among them saying
the same thing in a different language; and RFC 9457 §4 asks extension names to comprise only
ALPHA, DIGIT and `_`, *"so that it can be serialized in formats other than JSON"* — a dot is
outside that set, and the reason it gives applies wherever the name lives; the published
schema carries that rule as `propertyNames`. A prefix (`productCode`) is merely the weakest
of the three: correct, but it spells out a relationship the structure could express.

**`errors` carries several distinct failures, and nothing else.** RFC 9457 defines it as
*"an array that describes the details of each validation error"*, so it appears only when a
request genuinely failed in more than one place — `?limit=5000&countMode=maybe` reports both.
Each member is a **whole problem**: its own `type`, `title`, `status`, `detail` and
`metadata`, read exactly as a single-error body is read, with no reduced variant to learn.

This is why `expected` never needs a multi-parameter form, and the answer to the obvious
alternative — keying `given`/`expected` by parameter name inside one problem. That shape
fails three ways: it makes the client join two maps to learn one fact; it has nowhere to put
a failure with no parameter (a header, a body pointer); and decisively, the envelope's `type`
identifies *the* problem, so two parameters failing for different reasons could only ever be
named by one of them. Plurality belongs one level up, where the RFC already put it.

**A single failure is never wrapped.** One problem stays one problem, or every client unwraps
a one-element array forever for the common case. The multi-failure envelope's own type is
deliberately generic — `request-has-several-problems`, meaning "read `errors`" — and its `metadata` is
empty, since duplicating any member's circumstances there would invite branching on the
envelope and missing the rest.

A location is named through `ProblemMetadata`'s factories (`forParameter()`, `forHeader()`,
`forPointer()`), so a producer cannot invent a second spelling of the same location kind. The
constructor is for what they cannot express, such as `extra`.

**Core documents the vocabulary; a module documents its own problem types.** `ProblemSchema`
describes the envelope and `given`/`expected` — the members every problem type uses
identically — and nothing else. It must never name a domain concept: `product` in a core file
is the catalogue's word in the wrong module, it would be a central list going stale the first
time an exception is added without an entry, and since that same definition documents the
envelope *and* every member of `errors`, it would tell a client that a bad `limit` may carry
a product.

A module implements `DocumentsProblemType`, naming the exception it describes; the interface
is the whole registration (`_instanceof` tags it), and the factory publishes each as its own
component, named after the type in the map — `product-not-found` → `ProblemProductNotFound`, an
`allOf` of the base schema plus its own `metadata` members. The exception it names needs its own
entry; a type inherited from a parent is refused when the docs are generated. So is a second
description of one type, which would silently replace the first, in an order set by registration,
and likewise two types whose schema names come out the same.

To change a description you did not write, decorate its service **by its dotted id**
(`decorates: ajajaj.catalogue.product_not_found_documentation`). The decorator needs no tag.
**Decorating the class name replaces nothing in the docs**: for a description of this core that
name is only an alias, and Symfony moves no tag from an alias. The old description stays, without
an error if the decorator has no tag, and a tagged decorator is refused as a second description.

**A missing map entry and a second description show only when the docs are generated**: the
container compiles with either mistake in it. So `make ci` (`check-api-docs`) and the production
image build run
`bin/check-api-docs.sh`. It also fails when the document cannot be encoded, which the bare
`api:openapi:export` reports as success. **A shop with its own Dockerfile has to run the script
after `cache:warmup`**; without it the mistake shows when somebody asks for `/openapi`. A
compile-time check was not chosen: it would have to create the description classes while the
container is being built, so none of them could ask for a service. With the export they can, as
long as creating and reading one needs nothing the image build lacks: no database or other service
is running there, and the server's settings are not there either. `make check-api-docs` runs beside
the development services and local settings, so only the image build proves this, and the pull
request check does not build that image.

What keeps that honest for a client is the base schema saying openness is **expected and
bounded**: `additionalProperties: true` (RFC 9457 §3.2's MUST-ignore rule, in schema) plus
`propertyNames` carrying §4's naming rule. Note that `league/openapi-psr7-validator` ignores
`propertyNames` — verified, not assumed — so the contract test does not enforce it; it is
asserted directly instead.

Responses still reference the generic `Problem`. Pointing each operation at its specific type
needs a per-operation declaration of what it can throw, which is not derivable and is not
worth inventing for one type.

`given.parameter` follows the SmartBear problems-registry convention. The RFC itself defines
only `pointer`, a JSON Pointer into a request body — wrong for query parameters, and the
reason the two live under different keys rather than one overloaded member: a client must
never have to guess which addressing scheme it received. When the write API validates request
bodies, `given.pointer` is that member.

**`type` is a relative reference, and deployment-independent.** It was built from a
configurable base URL, which gave one error kind a different identifier per environment —
and RFC 9457 §3.1.1 makes a changed type URI a *new problem type*, so stage and production
were publishing what a client had to read as two unrelated errors. `/errors/<slug>` is the
whole value, identical everywhere. The RFC permits it: `type` is a URI **reference**, and
§3.1.1 tells consumers not to dereference it automatically, so it need not resolve. If
per-deployment documentation is ever wanted, it belongs in a member of its own — the
`doc_url`/`more_info` split Stripe and Twilio use, keeping a stable identifier apart from a
movable link.

**Debug is production plus members — never minus one, never altered.** The `exception` block
(class and source line) is debug-only and purely additive, so one published schema describes
both builds and a body valid in one environment is valid in the other. `metadata` is always
present, `{}` when the problem has no circumstances to report, so nobody has to wonder
whether a build stripped it.

`detail` is the single member that differs, and only because RFC 9457 defines it as prose
consumers must not parse: a 5xx outside debug is reduced to a generic line, since an
unexpected exception's message can carry a DSN with credentials. That reduction is the point
— it is why the rule is stated about members a client *branches on* rather than about bytes.
All of it is tested, including the additive rule itself — see `tests/Api/`.
