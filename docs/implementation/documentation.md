# Published documentation: how it is checked

The rules are in `CLAUDE.md` under "Published documentation"; the decisions behind them are in
[public-documentation.md](../public-documentation.md). This file is what each check does, and what
bites.

## Two folders, two jobs

- **`documentation/`** is what a shop or plugin author reads: how-to guides and reference. It is
  the source of the manual a shop is to serve at `/manual`.
- **`docs/`** is the decision record: why the core is shaped this way. It is not published as
  user documentation, and nothing in it is quoted into `documentation/` by hand.

## What fails the build

| What | Check | Where it runs |
|---|---|---|
| A code block that differs from the file it quotes | `DocumentationSnippetsTest` | `make test` |
| A problem type, query parameter or code sequence missing from its reference page, or a page entry the code no longer declares | `ReferencePagesTest` | `make test` |
| A relative link to a missing file, or a `#fragment` no heading produces | `make check-doc-links` (lychee, offline) | `make ci`, first |
| An `Added in vX.Y` badge naming no released minor of this branch's major | `make check-doc-badges` | `make ci`, first |
| An external link that stopped answering | `make check-external-links` (lychee, online) | weekly, by `.github/workflows/external-links.yml` |

The link and badge checks run before the image is built: they need neither, and a broken link
should not wait behind PHPStan.

## Snippets are quoted, never typed

A code block in `documentation/` follows a marker naming the file it quotes:

```text
<!-- snippet: tests/Docs/Example/Pricing/WholeUnitPriceResolver.php -->
```

`#name` after the path quotes only a region, the lines between `// region name` and
`// endregion` (`# region` in YAML). Region markers never reach the page. `make sync-doc-snippets`
refills every block; the suite fails while a page differs from what it would write, and the
failure says to run it.

- **A block with no marker on the line right above it is refused**, typed or not. A blank line
  between marker and block, which formatters like to add, would otherwise make the sync insert a
  fresh block and leave the old one below it, checked by nothing.
- **A marker must be spelt exactly, alone on its line**; one starting a line, list item or quote
  in any other spelling is refused rather than skipped, since a skipped marker is a block nobody
  checks.
- **Quote only `tests/Docs/Example/`** (`DocumentationSnippetsTest` refuses any other path, `..`
  resolved; the renderer itself quotes whatever it is given). Those classes are written to be
  copied, and each has a test beside it. A test's own fixture is not an example:
  `RecordingPipelineHook` keeps static state on purpose, which would be a bug in any real hook.
- **What a quote may hold:** no line that would close its block (a line of backticks alone).
- **An indented code block or a `<pre>` is not detected**; write neither.
- **A configuration snippet is a file the test loads.** `ExampleServices` loads an example's
  `services.yaml` into a container beside stand-ins for the core services it decorates, and the
  test compiles it, so the YAML a guide shows is YAML that wires.
- **Examples use `app.` service ids** on purpose: they are what a shop writes, and `ajajaj.` is the
  core's. Core's naming rules still apply to the classes (`…PipelineHook`, `…PriceResolver`).
- **After a sync, read the prose around the block.** The check proves the code is current, not
  that the sentence explaining it is.

### Why a PHP extractor and not embedmd

`embedmd` was what [public-documentation.md](../public-documentation.md) proved the idea with, run
by `go install` inside `golang:1-alpine`. That resolves a remote package on every build, which
[reproducible-image-builds.md](../reproducible-image-builds.md) rules out, and adds a second
toolchain for the work of one small class. `DocumentationSnippets` does the same in the container the
suite already runs in, and is tested like the rest of it.

The lychee image below is a remote pull too, but of the kind that document accepts for the base
image: pinned by digest, so content-addressed, and cached by the runner after the first pull. An
outage can stop a run that lacks it, never change what runs; `go install` re-resolves every time.

## Reference pages are checked both ways

`ReferencePagesTest` reads the code spans in a page's table rows and compares them, as sets, with
what the code declares through `DeclaresProblemTypes`, `DeclaresQueryParameters` and
`DeclaresCodeSequences`: a name added without a row fails, and a row whose name has gone fails. A
page lists names and what a client should do; what `/openapi` already publishes (status, title,
schema, description) is not copied into it.

The test environment registers plugin stand-ins for some of these tags, so the sets come from
`PublishedDeclarations` (a test service) which drops anything under `Ajajaj\Tests\`. A registry
would include them.

## Links: lychee, pinned by digest

One tool for internal links, anchors and external links, as public-documentation.md §4
recommends. The image is pinned by digest in the `Makefile`; `lychee.toml` holds the shared
settings.

- **Anchors are checked on the Markdown**, as GitHub renders it, because no HTML manual exists
  yet. Pages will be rendered per request, so where the check runs then is still open
  ([public-documentation.md](../public-documentation.md#settled-2026-12-06-a-shop-serves-its-own-manual-at-manual)).
- **`include_fragments` takes a string in the config file** (`"full"`). `true` works on the
  command line and fails the config parse.
- **lychee skips code spans**, which is what the dead-source policy below relies on.

### External links: the flakiness policy

- **Weekly, never on a pull request.** A site going down is not something a pull request broke or
  can fix, and a check that fails for reasons nobody can act on is the one people learn to ignore.
  It can also be run by hand from the Actions tab.
- **A 2xx or a 429 passes.** A rate limit says the page exists. Three retries, five seconds apart,
  twenty seconds each.
- **Only successes are cached**, for six days, so re-running after a fix asks only what failed.
- **Exclusions are in `lychee.toml`, each with its reason.** Today: `localhost`, and this
  repository's own issues and pull requests, which answer 404 without a login while it is private.
- **A dead source in `docs/` stays cited.** The decision record says what was read on a date, so
  its URL moves into a code span with the date it was found dead, which lychee does not check. A
  moved page gets its new URL instead.
- **Never widen `accept` to make a failure go away.** A page that answers 404 with a full body
  (public-documentation.md §4 has one) is excluded by name, with the reason.

## Badges

`Added in v2.1` anywhere in `documentation/` or `README.md` is a claim that minor 2.1 introduced
something. `bin/check-doc-badges.sh` refuses one that names a `.0` (a major needs no badge), a major
other than this branch's, or a minor with no `vX.Y.0` tag merged into `HEAD`. This branch's major is
that of the newest such tag; with none, as now, every badge fails.

It runs on the host, not in the app container, because it needs the repository's tags, which is
also why CI checks out the whole history (`fetch-depth: 0`). `tests/Docs/check-doc-badges-test.sh`
runs it against throwaway repositories first, one per rule.

## Not built yet

What [Issue #67](https://github.com/granam/ajajaj/issues/67) still asks for and this does not do:
the published manual, its major-version picker, the stub page for a page missing in another
version, and checking anchors on the rendered pages. Since 2026-12-06 a shop is to serve the
manual at `/manual`, rendered per request
([public-documentation.md](../public-documentation.md#settled-2026-12-06-a-shop-serves-its-own-manual-at-manual)).
