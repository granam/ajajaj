# Naming conventions

[CLAUDE.md](../../CLAUDE.md) keeps the short form. **Read this before naming a class, a method, a
service, a tag, anything a client sees, a database object, a test or a Make target.**

A rule marked ✔ is checked by `tests/CodingRules/NamingConventionsTest.php`. The others need a
reviewer.

## One concept, one word

| Write | Not | Where it applies |
|---|---|---|
| `allowed` | `supported`, `accepted`, `available` | the list of acceptable values in `metadata.expected` |
| admin | administrator | `AdminUser`, `AdminUserFactory`, `ajajaj:admin:create` |
| misshapen | misshaped | a value of the wrong shape |
| `countMode` | `count` | the query parameter, in code, errors and published descriptions |
| registry | vocabulary | the class holding what all modules declared (the *set* of names may still be called a vocabulary) |
| create | diff | writing a new migration |
| `…IncludesTax` | tax-inclusive | a boolean about a price; the two amounts are `gross` and `net` |
| `maximum`, `minimum` | `max`, `min` | constant names (`maxLength` stays: it is the JSON Schema keyword) |

The reverse holds too: **sibling classes never give one name two meanings.** A name that returns a
boolean on one of them does not return a list on another.

**Spelling is British in our own words.** A word that PHP, Symfony, HTTP or an RFC owns keeps its
spelling: `serialize`, `authorization`, `Content-Type`.

## Classes and interfaces

- ✔ No `Exception`, `Interface` or `Trait` suffix.
- An interface is a noun for a role (`ProductSource`) or a verb phrase for a capability
  (`DeclaresPermissions`, `ProvidesApiProblem`, `RelativelyOrdered`).
- ✔ **A class implementing one of our noun interfaces is named *how* + *interface*:**
  `DoctrineProductSource`, `AlwaysActiveHookActivation`, `RecordingPipelineHook`. The same shape
  serves a vendor interface that is a seam of ours (`NextrasMigrationsConfiguration`).
- A class implementing a capability is named for what it is: `CataloguePermissions` (module +
  what it declares), `ProductNotFoundDocumentation` (exception + `Documentation`).
- No `Ajajaj` prefix, because the namespace already says it. A Symfony bundle is the exception
  (`AjajajStateGuardBundle`): Symfony derives the configuration key from the class name.
- ✔ A short class name is used once across `src/` and `tests/`. A Foundry factory is therefore
  `<Entity>FoundryFactory`, which leaves `<Entity>Factory` to production code.
- The role is the suffix, and some roles have a folder: `*Command` in `Console/`, `*Documentation`
  in `<Module>/Api/Problem/`, `*Fixtures` in `DataFixtures/`; also `*Listener`, `*Pass` (compiler
  pass), `*Provider` and `*Processor` (API Platform).
- Words such as `Unknown…` and `Invalid…` start exception names. Other types say what they are:
  the enum choosing what to do with an unknown target is `UnknownTargetPolicy`.

Importing two classes with one short name has its own rule in CLAUDE.md, *Aliased imports*.

## Exceptions

- ✔ An exception is always in a folder named `Exception/`, never beside the code that throws it.
- ✔ One that renders a problem (`ProvidesApiProblem`) is in `<Module>/Api/Exception/`; for the
  `Api` module that is `Api/Exception/`.
- Any other one is in `Exception/` under the namespace whose contract it belongs to. A seam's
  exceptions stay with the seam: every `ProductSource` throws
  `Catalogue/Source/Exception/InvalidCursor`. What belongs to the module's model goes in
  `<Module>/Exception/`.
- The name says what went wrong. When it opens with one of these words, the word means this:

| Word | Meaning |
|---|---|
| `Unknown` | names nothing in a closed set |
| `Unsupported` | recognised, but cannot be served |
| `Unreadable` | could not be parsed (a 400) |
| `Invalid` | parsed, but breaks a rule |
| `Misshapen` | has the wrong shape |
| `Duplicate` | two claims of one name |
| `Malformed` | a declaration in code is badly written |
| `Unusable` | a caller supplied it, and it cannot be used as given |

A source's exception and the API exception it is translated into keep their own names
(`InvalidCursor` becomes `UnreadableCursor`).

## Methods and variables

- A Doctrine entity reads state with `getX()` and `isX()`. Everything else uses `x()` and `isX()`.
  A wrapper around a library keeps the library's names (`PlatformSchema::getTable()`).
- `setX($value)` when the method only stores what it is given. A domain verb when the change means
  more than that: `deactivate()`, `register()`, `assign()`.
- `withX()` returns a changed copy and never changes the object.
- Where one class offers an operation for one and for many, one is the plain verb and many is
  `<verb>Many()`; one subject over many contexts is `<verb>Across()`.
- A boolean method reads as a question or a claim (`isGuest()`, `accepts()`,
  `matchesFingerprint()`). A method returning a list is a plural noun (`permissionNames()`).
- No abbreviations and no single letters. A parameter name inherited from a vendor signature stays
  (`$em` in `generateId()`), because a caller may pass it by name.

## Constants and keys

- `UPPER_SNAKE_CASE`.
- ✔ `MAXIMUM_` and `MINIMUM_` in full.
- ✔ A constant holding a regular expression ends in `_PATTERN`.
- ✔ A key we put on a request, in a route's defaults or in an operation's `extraProperties` starts
  with `_ajajaj_`.

## Services, tags and parameters

- ✔ **A service ID is `ajajaj.<module>.<thing>`, three parts.** Sub-namespaces never appear.
- ✔ `<module>` is the first namespace below `Ajajaj\`, in snake_case; `Controller` counts as `api`.
- ✔ `<thing>` is, in snake_case, the interface's name for a seam and the class's name for anything
  else. A leading word that repeats the module is dropped: `ApiFormatNegotiator` is
  `ajajaj.api.format_negotiator`, `MigrationRunner` is `ajajaj.migrations.runner`. For a vendor
  seam it is the vendor interface's role (`ajajaj.migrations.configuration`).
- A connection or other vendor object is named for its role (`ajajaj.api.idempotency_valkey`).
- ✔ Every service in `src/` has such an ID. Data fixtures are the exception: their base class is
  not installed in production, so a definition in `services.yaml` would break that build.
- In tests, ✔ a public alias is `test.` + the real ID, and ✔ a test-only service is
  `ajajaj.test.<thing>`.
- ✔ **A tag is `ajajaj.<module>.<thing>`, singular:** it names what *one* tagged service is, as
  Symfony's `kernel.event_listener` does (`ajajaj.authorization.permission_declaration`).
- A parameter is `ajajaj.<module>.<name>`, with a feature segment when a feature has several
  settings (`ajajaj.api.idempotency.retention_seconds`).

When to add the class-name alias is in
[services-and-interfaces.md](services-and-interfaces.md).

## Names that others depend on

Renaming one of these breaks a client, a plugin or a deployment, so get it right the first time.

- Query parameters and response members are camelCase; headers follow HTTP. A parameter is named
  for what it takes (`countMode`). Error details, OpenAPI descriptions and docblocks use its
  current name.
- ✔ A problem slug is its exception's class name in kebab-case, and `<Class>Documentation`
  documents it. The envelope for several problems, `invalid-request`, is the one exception.
- In `metadata.expected`, a limit on a value uses the JSON Schema keyword (`minimum`, `maximum`,
  `maxLength`, `pattern`), a list of acceptable values is `allowed`, and anything else is named for
  what was expected (`permission`, `parameter`). A rule relating two parameters names the other
  one (`priceMax`), never `maximum`, which means the largest value *this* parameter may take.
- `metadata.given.parameter` always names a declared query parameter. Any other fact goes into a
  named object (`product: {code}`, `filter: {field}`).
- A console command is `ajajaj:<subject>:<verb>`.
- **One operation has one verb** in the command, the seam method and the Make target: `continue`,
  `reset`, `create`.
- Environment variables: our settings are `AJAJAJ_*`. A connection string keeps the ecosystem's
  name (`DATABASE_URL`, `VALKEY_URL`), and Symfony's stay `APP_*`. A published host port is
  `<WHAT>_HOST_MAPPING_PORT`, with its own `<WHAT>` for each environment: `APP_` (development),
  `PROD_` (the production image run locally), `DEPLOY_` (the deployed server).

## Database

- Tables are singular and snake_case, as are columns. (`app_user`, because `user` is reserved.)
- ✔ A boolean column is `is_<state>`. The PHP property and the API member keep the bare word:
  `ProductVariant::$available` is stored in `is_available`.
- ✔ An index we name is `idx_<table>_<what>`, a unique one `uniq_<table>_<what>`. A name Doctrine
  generated (`IDX_…`, `UNIQ_…`) stays. PostgreSQL cuts a name after 63 characters.
- Foreign key names carry no rule, because the ORM mapping cannot set them, and neither do the
  names PostgreSQL gives `NOT NULL` constraints, which outlive a renamed column. Never depend on
  either.
- A code sequence is `<prefix>_code_seq`.
- A migration file is `YYYY-MM-DD-HHMMSS-kebab-label`, ending `.sql` or `.schema.php`. A merged
  migration is never edited, so old names live on inside old files.

## Tests

- ✔ A test named after a class is in the folder that mirrors the class's folder.
- A test of behaviour across classes is named as a sentence (`NoEtagIsPublishedTest`), and one
  that drives an endpoint may end `…EndpointTest`. A name must not read as the unit test of a
  class the file does not test.
- Test methods are snake_case sentences with `#[Test]`.
- ✔ A data provider has no `provide` prefix: name it with a plural noun for its cases
  (`unacceptableCodes`).
- A test double is named for what it does, then the interface (`RecordingPipelineHook`). Shared
  ones live in `Fixture/`.

## Files and Make targets

- Documents are `kebab-case.md` and configuration is `snake_case.yaml`.
- In `bin/`, a script run by its path is kebab-case with `.sh` or `.php`, a command wrapper has no
  extension, and a leading `_` marks a file that is sourced, never run.
- A Make target is one word (`test`, `fix`, `ecs`, `fixtures`) or verb first (`lint-yaml`,
  `check-no-final`, `build-prod`).
