# Publishing documentation: what the field does, and what we take from it

The evidence behind [issue #67](https://github.com/granam/ajajaj/issues/67). That issue states the
decisions; this document is why they are those decisions, and what would have to be re-checked to
overturn one.

Seven e-shop cores and four exemplars outside e-commerce were studied — the exemplars because the
brief named them: Dart and Flutter as the standard to aim at, Symfony as "almost perfect", Sylius as
good-and-bad with versioning the worst part, and PHP's own documentation as explicitly **not** a
source of inspiration.

## Evidence discipline

Same two strengths as `core-survey.md` and `use-cases.md`, and the difference still matters:

- **[read]** — the page was fetched and read, or the file was read on disk. Specifics are from it.
- **[search]** — from a search-result summary. Directionally reliable; re-read before deciding.

All sources consulted **2026-08-31**, tagged `[S1]`…`[S13]` in [Sources](#sources).

Two claims in issue #67 are **not** carried into this document, because they could not be traced
back to a command anyone can re-run: Shopware's *"~3,494 inline fenced blocks (1,011 PHP)"* and its
*"31 file-imports"*. They appear in a research agent's report with no visible derivation. The
argument they support — that nobody in e-commerce tests documentation code — survives without them,
on evidence that *is* traceable (§3). Treat the numbers as unverified until someone counts again.

## 1. Versioning splits the field, and the closest analogue pays for it

This is the brief's sharpest complaint — *"lack of versions - I can not pick docs for my version of
eshop core"* — so it got the most attention, and it produced the survey's one significant
correction.

| Project | Versioning | Evidence |
|---|---|---|
| **Shopware** (PHP/Symfony) | **3 live versions**, branch-per-version, N full builds | `/docs/v6.6/` `/docs/v6.5/` `/docs/v6.7/` → 200; `/docs/v6.4/` → 404, branch kept `[S1]` |
| **Saleor** | **Deleted** the versioning it had | no `versions.json`, no `versioned_docs/`; 174 Vercel 308 redirects absorb the old scheme `[S2]` |
| **Sylius** | Never had it | `[S3]` |
| **Symfony** | Per-branch, the model we are copying | `[S4]` |

**The Shopware finding was wrong on the first pass, and the correction is instructive.** The initial
probe reported *no* version selector: `/v6.5/` 404s, and the navbar HTML contains no switcher. Both
observations were accurate and the conclusion was false. The correct path carries a `/docs/` segment,
and the switcher is a custom sidebar component (`SwagSidebarVersionSwitcher`) that a navbar check
cannot see. Re-probing found `/docs/v6.6/`, `/docs/v6.5/`, `/docs/v6.7/` all 200 and `/docs/v6.4/`
404 — retired from the build, its git branch kept — with the switcher markup served in the page:

```html
<option value="docs">v6.7 (stable)</option>
<option value="docs/v6.6" selected>v6.6</option>
<option value="docs/v6.5">v6.5</option>
```

plus a *"You are viewing an outdated version"* banner. Mechanism, from `.vitepress/portal.json`: one
git branch per version, stable served unprefixed, older majors under a path segment `[S1]`.

Worth recording as method, not just as a fact: **an absent-looking feature was absent from the place
it was looked for.** A negative finding about a docs site needs the positive control — probe the URL
form the site actually uses, and read the served HTML, not the navbar.

**So the closest analogue to our stack does what the brief asks for, and it is not free**: N full
builds, and a fix ported by hand to N branches. Docusaurus's own maintainers say the same thing
about the cost in general terms — *"Most of the time, you don't need versioning as it will just
increase your build time, and introduce complexity to your codebase"*, and *"try to keep the number
of your versions below 10"* `[S5]`. Both Jest and Docusaurus keep actively-built versions few and
archive the rest as immutable deployments.

That is the argument for **majors only**: it is the granularity that keeps N small enough for the
cost to stay bounded, and minor-level granularity can be added later without changing the URL
scheme.

## 2. Diátaxis: what our `docs/` is, and what it is missing

Diátaxis names four documentation needs — tutorials, how-to guides, reference, explanation — and
claims the set is complete: *"There are only two dimensions, and they don't just cover the entire
territory, they define it… there could not be three, or five"* `[S6]`.

Adopted by Canonical (whose author, Daniele Procida, works there), Cloudflare and Gatsby `[S7]`.
**A negative worth recording: "Diataxis" appears nowhere in the Django source tree**, despite Django
being widely cited as an example of it — the resemblance is convergent, not adopted `[S6]`.

The framework is useful here mainly as a diagnosis. **`docs/` today is one quadrant.** Its files are
decision records with sections like "Cost, honestly" and "Not decided" — that is *explanation*, and
it is good explanation. There is no tutorial, no how-to, and no reference. Nothing teaches a plugin
author to write a `PipelineHook`.

That is the gap #67 exists to close, and it says something about sequencing: the explanation quadrant
is the one that is hardest to retrofit and we already have it. What is missing is the part that is
mechanical to generate — reference from the 21 interfaces in `src/` whose docblocks are already
publishable prose — and the part that needs writing by hand, the how-to guides.

## 3. Nobody in e-commerce tests documentation code

The brief's hardest requirement — *"every code snippet should be verified by tests that it can be
copy-pasted and used"* — turns out to be ahead of every surveyed vendor.

- **Saleor** generates its entire GraphQL API reference from the schema (`docusaurus graphql-to-doc`,
  schema pulled from the code repo's `main`, `rm -rf` before regeneration so deleted types
  disappear). The *guides*, however, appear hand-written and untested `[S2]`.
- **Shopware** mirrors ADRs and coding guidelines out of the code repo on a 3-hourly cron, opening a
  bot PR — verified end-to-end from a local clone to the live URL `[S1]`. Its prose snippets are not
  compiled or executed.
- **Sylius** writes code blocks by hand: one sampled 1.14 page has 18 `.. code-block::` directives
  and zero includes `[S3]`.

**What Shopware has instead of tests is a drift alarm**, and it is cheap enough to be worth knowing
about: an HTML comment carrying `WATCHER_URL` + `WATCHER_HASH` + `WATCHER_CONTAINS`, md5'd in CI,
falling back to a substring check, failing when the documented thing disappears `[S1]`.

**Symfony's governance detail matters more than its toolchain.** It builds RST with its own
PHP parser (`symfony-tools/docs-builder` over `doctrine/rst-parser` — no Sphinx, no Python), having
moved off Sphinx because *"it's too strict and unforgiving"* and written in a language they
*"don't know well"* `[S4]`. But the finding to act on is that **only DOCtor-RST is a hard gate**;
the build and the code-block checker are both `continue-on-error: true`, i.e. advisory `[S4]`. A
check that cannot fail a build is a check nobody fixes.

### Dart is the standard worth copying, and it is stronger than doctests

The brief named Dart, and it holds up. Excerpts are pulled from `examples/` — **real apps with their
own `pubspec.yaml` and real dependencies**, analyzed and tested — into markdown via
`<?code-excerpt "path (region)"?>`, with `#docregion` / `#enddocregion` markers in the source `[S8]`.
So the narrative claim is guarded by an assertion in CI, not merely by the snippet parsing.

Two corrections to priors, both verified: the sites are built with **Jaspr** (a Dart web framework),
not Jekyll — the Dart docs are written in Dart. And the excerpter is an **in-repo package**
(`flutter/website/packages/excerpter`), not published on pub.dev; `code_excerpt_updater` and
`code_excerpter` both 404 there `[S8]`.

### Why we extract rather than execute — proved on this repo

The tempting reading of "copy-pasteable" is a gate that runs every fenced block. Tested against the
"Interface first, always" snippet in our own `CLAUDE.md`, which is *correct documentation*:

| check | result |
|---|---|
| `php -l` | passes |
| actually loading it | `Fatal error: Class S3ImageStorage contains 1 abstract method and must therefore be declared abstract` |
| PHPStan level 9 | 3 errors, exit 1 — `ImageSource`/`ImagePath` "invalid type" (illustrative), plus the elided body |

**A run-every-block gate rejects good documentation** and pressures rewriting it into
complete-but-worse code. Psalm — the only major PHP project doing this — pays with roughly 25
special-case skips in `tests/DocumentationTest.php` `[S9]`.

Extraction was proved end-to-end instead, against this repo's real `PipelineHook`, with `embedmd`
run from `golang:1-alpine`:

```
marker-only page   --(embedmd -w)-->  filled from compiled source
in sync            --(embedmd -d)-->  exit 0
source refactored  --(embedmd -d)-->  exit 2 + the exact diff
```

Regex delimiters (`/    public function stage/ /^    }/`) survive line-number changes; it writes
plain `.md` that GitHub still renders; and it puts no JS toolchain in the tree, which the
"none, and that is the decision" rule requires `[S10]`.

**This meets the brief's requirement more strongly than a block-runner would.** A snippet is
copy-pasteable because the suite compiles and asserts the file it came from — not because a linter
parsed the markdown.

**One constraint found while proving it.** `tests/Pipeline/Fixture/RecordingPipelineHook.php` is compiled and
exercised, but its own docblock says the static recorder *"would be a bug in any real hook — under
worker mode it would leak across requests"*. Extracting arbitrary test internals would publish
anti-patterns as canonical examples. Doc examples therefore need dedicated fixtures under
`tests/Docs/Example/` — real classes, asserted by a test, written **to be** examples. Dart's model
exactly.

## 4. Link checking: one tool does all four jobs

The brief asks for external links, internal hrefs, and `#anchors` — including, by implication,
anchors on remote pages. Eight tools were compared `[S11]`:

| Tool | External | Internal | Local anchors | Remote anchors | Input |
|---|---|---|---|---|---|
| **lychee** | ✅ | ✅ | ✅ `--include-fragments` | ✅ since v0.19.0 | Markdown, HTML, rST |
| htmltest | ✅ | ✅ | ✅ | ❌ unimplemented | built HTML only |
| muffet | ✅ | crawls | ✅ | ✅ | live site |
| Docusaurus `onBrokenLinks` | ❌ **never** | ✅ | ✅ | ❌ | its own build |
| remark-validate-links | ❌ **never** | ✅ | ✅ | ❌ | Markdown |

**lychee is the recommendation**: the only tool covering all four, Rust, available as a Docker image,
with a cache (`.lycheecache`, `--max-cache-age`) and per-host rate limiting. Remote fragments landed
in v0.19.0 (2025-06-11) `[S11]`.

Two caveats to write into the configuration rather than discover later. Remote fragment checking
**needs the response body, so only GET requests** — a link satisfied by HEAD has its fragment
unchecked. And **a static-site generator's own link check is not a substitute**: Docusaurus's
`onBrokenLinks` never checks external links at all `[S12]`.

**The flakiness trap is real and has a concrete instance.**
`shopware.stoplight.io/docs/store-api/` returns **HTTP 404 with a 444 KB fully-rendering body**
`[S1]` — a status-code-only checker calls a working page broken. External checking therefore runs on
a schedule with a cache and an allow-list, not on every PR, or it becomes the check everyone learns
to ignore.

## 5. What this leaves for #67

The decisions in #67 §"Decisions taken" are the user's design (docs on the code branch, one branch
per major, minors tagged, picker switches majors, `Added in v2.1` badges with no `Added in v2.0`,
migration guides unversioned). This document is the evidence they were taken against; it does not
restate them.

Two things it deliberately does not settle:

**Where a published site is built and hosted.** Shopware's multi-repo embed model — content-only
repos symlinked into a build repo that patches VitePress, six content repos on one domain `[S1]` —
is the most elaborate arrangement surveyed and solves a problem we do not have. Symfony's ~90-line
`build.php` is the other end `[S4]`. The choice interacts with the "no JS/TS toolchain" rule and
with CI running on a 4 GB box, and it should be made against a real build, not in the abstract.
(Where it is served was settled on 2026-12-06:
[a shop serves its own manual](#settled-2026-12-06-a-shop-serves-its-own-manual-at-manual).)

**Whether the reference quadrant is generated or written.** The 21 interfaces in `src/` already
carry publishable docblocks (#67 says nineteen; counted 2026-09-01). Saleor generates its whole
reference from a schema `[S2]` and Vendure from TypeScript source `[S13]`; PHP has no equivalent
that was found to be worth adopting. Extraction
(§3) covers examples, not API listings.

### Settled since, in building the checks

Recorded here rather than by rewriting the sections above; the detail is in
[implementation/documentation.md](implementation/documentation.md).

- **Snippets are extracted by a PHP class in the test suite, not by embedmd.** The proof above
  ran `go install` inside `golang:1-alpine`, which resolves a remote package on every build, and
  [reproducible-image-builds.md](reproducible-image-builds.md) rules that out. The model is
  unchanged: markers in the page, source files the suite runs.
- **lychee does the link checking, as §4 recommends**, pinned by image digest: offline in
  `make ci` for files and anchors, online once a week for external links.
- **Anchors are checked on the Markdown for now**, because no HTML manual exists yet.

### Settled 2026-12-06: a shop serves its own manual at `/manual`

- **The core is to serve the manual itself, at `GET /manual`.** No separate site is needed to read
  a shop's own manual: someone running a shop on their own server gets it with no subdomain, DNS
  record or second web server to set up. Simplicity for that reader decided it.
- **The manual is HTML, and content negotiation decides who answers.** A request asking for HTML,
  or naming no media type, gets the manual. A request for JSON is not for the manual at all: it
  reaches whatever API endpoint is at `/manual`, if one is. So `/manual` stays free for an API
  resource. (`GET /` in [PR #132](https://github.com/granam/ajajaj/pull/132) splits the same way
  but defaults the other way: no `Accept` there gets JSON.)
- **Each major has its own manual**, and a deployment serves the one of the major it runs, so what
  a reader sees matches the code answering them.
- **Public, but answered only in development or when configuration enables it.** Otherwise no
  manual is served, while an API endpoint at `/manual` still answers JSON.
- **Rendered per request from `documentation/`, and cached.** No build step and no generated
  files. The image has to carry `documentation/` then, which `.dockerignore` excludes today with
  every `*.md`.

Not decided yet:

- The picker of [Issue #67](https://github.com/granam/ajajaj/issues/67): one deployment holds only
  its own major. Whether it links other majors to a public copy, or shows no picker, and so
  whether a major appears in the path (`/manual/v2/…`).
- Links from `documentation/` into `docs/`: `docs/` is not served, so such a link leads nowhere
  in the manual, although the offline check passes it as a file in the repository.
- The stub page for a page missing in another major, and the build check listing such pages:
  one deployment knows only its own major's pages.
- Where the unversioned migration guides are served:
  [Issue #67](https://github.com/granam/ajajaj/issues/67) puts them at `/migrations/` on `main`
  only. A copy under `/manual/` in every image, a public site, or a root `/migrations` route.
- How one path is shared. Symfony matches one route per path and method. An API Platform
  operation at `/manual` would answer a browser with its JSON, because the browser's `*/*`
  matches, and a bare `text/html` with `api-format-not-supported`. So the manual needs a dispatch
  of its own: a mechanism like `AlsoServedMediaTypes` from
  [PR #132](https://github.com/granam/ajajaj/pull/132), a route condition, or one controller.
- Which side a wildcard gets (`*/*`, as curl sends), and a header ranking HTML and JSON equally.
- How the manual meets the API version negotiation every other route goes through, probably as an
  `UnversionedRoute`, and what a disabled manual answers to a browser.
- How a relative `.md` link in `documentation/` becomes a URL under `/manual`.
- Where the anchor check runs once pages are rendered only by the running app: today it reads the
  Markdown files on disk.

## Sources

All consulted 2026-08-31. `[read]` = page fetched and read, or file read on disk; `[search]` =
search-result summary only, details unverified.

| # | Source | Used for |
|---|---|---|
| `[S1]` | [developer.shopware.com](https://developer.shopware.com/) — live probes of `/docs/v6.4…v6.7/`, served switcher markup, `.vitepress/portal.json`; [shopware/docs](https://github.com/shopware/docs) and [shopware/developer-portal](https://github.com/shopware/developer-portal) `package.json`; `.github/workflows/update-adrs.yml`, `watcher.yml` [read] | Three live versions and the retired fourth; `SwagSidebarVersionSwitcher`; branch-per-version; multi-repo embed model; ADR cron mirror; `WATCHER_*` drift alarm; the Stoplight 404-with-body trap |
| `[S2]` | [docs.saleor.io](https://docs.saleor.io/) live HTML; [saleor/saleor-docs](https://github.com/saleor/saleor-docs) `package.json`, `docusaurus.config.js`, `vercel.json` [read] | No `versions.json`/`versioned_docs/`; 174 Vercel 308 redirects and the catch-all; `graphql-to-doc` generation from the code repo's schema |
| `[S3]` | [docs.sylius.com](https://docs.sylius.com/); [Sylius 1.14 `docs/customization/model.rst`](https://raw.githubusercontent.com/Sylius/Sylius/1.14/docs/customization/model.rst) [read] | No version picker; 18 hand-written `code-block` directives and 0 includes in the sampled page |
| `[S4]` | [symfony/symfony-docs 7.4](https://github.com/symfony/symfony-docs) `_build/composer.json`, `_build/build.php`, `contributing/documentation/*.rst`, CI workflow; [Redesigning the Symfony Docs Website](https://symfony.com/blog/redesigning-the-symfony-docs-website) [read] | `symfony-tools/docs-builder` over `doctrine/rst-parser`; the quoted Sphinx rationale; **only DOCtor-RST is a hard gate**, build and code-block checker are `continue-on-error` |
| `[S5]` | [Docusaurus versioning](https://docusaurus.io/docs/versioning) and [plugin-content-docs options](https://docusaurus.io/docs/api/plugins/@docusaurus/plugin-content-docs) [read] | The maintainers' own cost warnings; "below 10 versions"; `banner: unmaintained`, `noIndex`, `onlyIncludeVersions`; archive-as-immutable-deployment |
| `[S6]` | [diataxis.fr](https://diataxis.fr/) foundations/map/adoption, and the [canonical RST source](https://github.com/evildmp/diataxis-documentation-framework) [read] | The four quadrants and the completeness claim, quoted from source; Django tree contains no "Diataxis" |
| `[S7]` | [Canonical](https://ubuntu.com/blog/diataxis-a-new-foundation-for-canonical-documentation), [Cloudflare style guide](https://developers.cloudflare.com/style-guide/documentation-content-strategy/content-types/), [Gatsby docs structure](https://github.com/gatsbyjs/gatsby/blob/master/docs/contributing/docs-contributions/docs-structure.md) [read] | Who has actually adopted it |
| `[S8]` | [flutter/website](https://github.com/flutter/website) `pubspec.yaml`, `AGENTS.md`, `packages/excerpter/README.md`; [dart-lang/site-www](https://github.com/dart-lang/site-www) README; `examples/cookbook/networking/fetch_data/` [read] | Jaspr not Jekyll; in-repo excerpter, not on pub.dev; `#docregion`/`<?code-excerpt?>`; excerpts come from analyzed, tested example apps |
| `[S9]` | [Psalm `tests/DocumentationTest.php`](https://github.com/vimeo/psalm) [read] | Parses fenced PHP blocks from `docs/running_psalm/issues/*.md`; `testAllIssuesCovered()` asserts the documented set equals the real set; ~25 per-block escape hatches |
| `[S10]` | [campoy/embedmd](https://github.com/campoy/embedmd) README and `main.go`; local `docker run golang:1-alpine` probe against this repo's `PipelineHook` [read] | `-w` fills, `-d` diffs with exit 2; regex delimiters survive line moves; no JS toolchain |
| `[S11]` | [lychee](https://lychee.cli.rs/guides/cli/) CLI docs + [`lychee.example.toml`](https://github.com/lycheeverse/lychee); [htmltest](https://github.com/wjdp/htmltest), [muffet](https://github.com/raviqqe/muffet), [linkinator](https://github.com/JustinBeckwith/linkinator), [markdown-link-check](https://github.com/tcort/markdown-link-check), [remark-validate-links](https://github.com/remarkjs/remark-validate-links) READMEs [read] | The capability matrix; `--include-fragments` since v0.19.0 and the GET-only caveat; caching and per-host limits |
| `[S12]` | [Docusaurus broken-links config](https://docusaurus.io/docs/api/docusaurus-config#onBrokenLinks) (moved from `https://docusaurus.io/docs/configuration#broken-links-checker`) and issue #3193, `https://github.com/facebook/docusaurus/issues/3193` (404 when checked on 2026-12-06) [read] | `onBrokenLinks` never checks external links |
| `[S13]` | [Vendure docs-generator](https://github.com/vendure-ecommerce/vendure/tree/master/scripts/docs) [read] | Reference generated from TypeScript source via JSDoc tags |
