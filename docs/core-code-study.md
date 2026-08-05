# Reading other cores' source

`core-survey.md` compared cores from **documentation**. This is the follow-up that reads their
**code**, because documentation describes intent while code shows what intent survived contact with
reality — and the interesting parts (where an abstraction leaks, what a comment apologises for) only
exist in the source.

## Setup

Seven cores are cloned into `reference/`, which is **gitignored**:

| Core | Stack | Why it is here |
|---|---|---|
| Sylius | PHP / Symfony | Our structural reference; closest to what we are building |
| Shopware 6 | PHP / Symfony | Closest peer; the only surveyed core with a runtime extension model |
| WooCommerce | PHP / WordPress | The clearest split between mutating and notifying hooks (`apply_filters`/`do_action`) |
| Saleor | Python / GraphQL | API-first held strictly, the rule we also committed to |
| Medusa | TypeScript | Modular commerce modules |
| Vendure | TypeScript | Plugin-first, explicit about its compile-time boundary |
| Spree | Ruby on Rails | Long-lived extensible core; separates three kinds of "attribute" |

```bash
# re-create if needed — shallow, current code only, no history
git clone --depth 1 https://github.com/Sylius/Sylius.git reference/sylius
# … see the clone script in this document's commit
```

**`reference/` is read-only reference, never a dependency.** Nothing in `src/` may import from it,
and no code is copied wholesale. Licences differ across these projects and several are incompatible
with unexamined reuse — the point is to learn what problems exist and which solutions survived, not
to lift implementations.

## Four axes

Chosen because each is a decision we are about to make and cannot cheaply reverse:

1. **Product data model** — the product/variant split, and the attribute/taxonomy/option/facet
   distinction. Our audit found one concept (active ingredient) must be both a browsable category
   and a filter facet; that is the question to answer.
2. **Events and hooks** — whether other cores separate mutable interception from fire-and-forget
   notification, whether anyone lets plugins modify a query before execution, and whether anyone
   has solved relative listener ordering.
3. **Pagination and list APIs** — offset vs cursor, the cost of total counts, and how filters are
   expressed so a plugin can add one without touching core.
4. **Search integration** — index structure, indexing lifecycle, and the multi-select facet
   counting problem our shop demonstrably requires.

## Method, and its limits

Each axis is read across all seven cores by a dedicated pass, with **file:line citations required
for every claim** and "not checked" preferred over a plausible guess. That convention is inherited
from the sibling audit documents and matters more here, not less: it is very easy to read a class
name and infer a design that the implementation does not actually have.

Two limits worth stating up front:

- **Code was read, not run.** No core was installed, exercised or profiled. Claims about behaviour
  under load, or about what happens when a backend fails, are read from code paths rather than
  observed.
- **A shallow clone is a snapshot.** These are the default branches as of the clone date, which for
  several cores is a development branch rather than a stable release.

## Findings

Per-axis findings follow as they are produced. Each should end with a verdict in our terms — *steal
this / avoid this and why* — rather than a neutral summary, since the purpose is to make our
decisions, not to document theirs.
