# Code style and static analysis

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing the ECS, PHPStan or Rector configuration.**

## Code style and static analysis

```bash
make static          # every check: composer validate, YAML lint, ECS, schema validate, PHPStan, composer audit
make fix             # rewrites: ECS formatting, then Rector's safe rules
make preview-rector  # what `make fix` would change, without changing it
```

`make static` is called by `make ci`, so a tool added to `static` is a tool CI runs —
there is no second entry point to remember. Ordered cheapest-first, so a config typo does
not wait behind PHPStan.

**`doctrine:schema:validate` runs here**, and is the only check that catches mapping
drift — entities and database describing different schemas. It needs a migrated
database, which `make ci` has by that point via `init-test`. It was unusable until the
code sequences were declared rather than ignored (see [migrations.md](migrations.md)): a
validator that fails on every real database is one nobody reads, and the noise trains
people to ignore the one command whose whole purpose is to be believed.

**PHPStan runs at level 9**, configured in `phpstan.dist.neon`. `src/` passes it with
nothing ignored: every `mixed` crossing from Doctrine or the framework into typed code is
narrowed where it enters, rather than cast and hoped for. `phpstan-baseline.neon` holds
**111 errors, all in `tests/`, all one shape** — indexing into a decoded JSON body, which
is `array<string, mixed>` by construction. Ratchet by emptying the baseline, not by
lowering the level.

Two configuration details that are easy to get wrong here:

- **The container XML is under `build/`, not `var/cache/`** — this project splits Symfony's
  cache in two (see `APP_BUILD_DIR` in the Dockerfile). Pointed at `var/cache/test`,
  `phpstan-symfony` finds nothing and *silently stops resolving service ids* rather than
  failing, so the analysis quietly gets weaker.
- **`assert()` is live in dev and test** (`zend.assertions=1`, `assert.exception=1` in
  `frankenphp/conf.d/30-app.dev.ini`), and compiled out in prod. So an `assert()` written
  to narrow a type for PHPStan is an executable claim, not an annotation: one that is
  merely plausible fails a test. `assert(\is_scalar($id))` on a Doctrine array result did
  exactly that — the id column is mapped, so it hydrates as a `Uuid` object.

**ECS enforces PER-CS 2.0 and little else** (`ecs.php`). The codebase was written to PSR-12
by hand before any of this ran, so the job is to stop style being reviewable content, not
to impose a second opinion. Rules on top of the standard each catch something a reviewer
would otherwise have to notice: an unused import, an import list out of order, a missing
`strict_types`.

**Rector is not part of `make static`, deliberately** — a check that rewrites code is not a
check. It runs from `make fix`, so its output is always a diff someone reads. Its skip list
in `rector.php` is the interesting part, because several of its rules actively fight
decisions recorded in [CLAUDE.md](../../CLAUDE.md) and these notes, or lose information:

| Skipped rule | Why |
|---|---|
| `FlipTypeControlToUseExclusiveTypeRector` | Rewrites `!== null` into `instanceof`, which this project forbids outright (the reason is beside the skip in `rector.php`) |
| `ClassPropertyAssignToConstructorPromotionRector` | Promotion **drops the comments attached to the property** — it deleted the paragraph explaining `Product::$code`'s deliberately permissive pattern |
| `LocallyCalledStaticMethodToNonStaticRector` | A private helper that reads no state says so by being `static` |
| `SortCallLikeNamedArgsRector` | Named arguments exist so a call reads in the order that explains it |
| `ThrowWithPreviousExceptionRector` | Fills an exception's `$code` from a *different* exception's number |

Rector's own rules ship under namespaces that are not guessable (`FlipTypeControl…` is
under `CodeQuality`, not `TypeDeclaration`); look the class up rather than inferring it, or
the skip silently does not apply — Rector does error on an unknown skip entry, which is the
only reason this was caught.

**`src/Rector/` is excluded from service discovery in `config/services.yaml`.** Rector ships
its own unprefixed `nikic/php-parser`, and reflecting a rule class during container compile
autoloads it, baking Rector's path into the compiled container — a fatal `Cannot declare
interface PhpParser\NodeVisitor` at runtime. Nothing lives there yet; the exclusion is what
keeps adding the first custom rule from breaking the container.

### JavaScript and TypeScript: none, and that is the decision

**No JS/TS toolchain is installed, because there is next to no JS/TS.** There is no
`package.json` and no `assets/`. Apart from the one script described below, the only `.js` in
the tree is API Platform's published Swagger/ReDoc bundle under `public/bundles/`, a vendored
artefact `assets:install` copies.

This core is API-only and stays that way: it publishes a contract, and a storefront or
admin UI is a *consumer* of it, built and linted in its own repository. So there is no
toolchain to retrofit here later either — the expensive order the question was worried
about does not arise, because the frontend never lands in this tree.

If that ever changes, pick the toolchain *before* the first file: **Biome** (formatter and
linter in one, minimal config) rather than the ESLint + Prettier pair, unless a framework
choice forces otherwise.

**One script of our own exists:** `public/swagger-ui/access-token-login.js` adds a login form
and prefix trimming to Swagger UI's Authorize dialog (see authorization.md). It is plain
JavaScript, served as is, with no build and no package. It is the first file the paragraph above
anticipated, and the owner decided it gets no Biome (2026-12-07). A second script of our own, or
JavaScript that needs a build or a package, reopens the question.

**Also deliberately absent:** `hadolint` for the Dockerfile and `markdownlint` for `docs/`.
Both were considered and left out — each adds a binary to install in the image for a file
class that changes rarely and is read by humans, and `docs/` is prose whose line-wrapping
rules would be arbitrary. `lint:yaml` earns its place instead because `config/` is where a
typo costs most: a malformed service file surfaces when the container compiles, which in
prod is during a deploy.
