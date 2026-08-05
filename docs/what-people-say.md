# What people say about e-shop cores

`core-survey.md` read documentation and `core-code-study.md` read source. Both answer *how these
systems are built*. Neither answers **what it is like to live with them** — which is a different
question, and the one that decides whether a core is still pleasant in year three.

Three audiences, deliberately kept apart because they want incompatible things:

- **Developers** — who extend and upgrade the thing.
- **Merchants** — who run a shop on it every day.
- **Shoppers** — who never know which core they are using, and whose behaviour is measurable.

## Why this is worth doing separately

The code study tells us what a design *is*. It cannot tell us that a design is widely regretted, that
upgrades strand people on old versions, or that an admin screen is loathed by the person using it
forty times a day. Those only show up in complaints.

The merchant question is the one most directly load-bearing for us. `shoptet-audit.md` establishes
what the shop *uses*; it does not establish what the shop finds painful, or what would make a
migration feel like an upgrade rather than a lateral move. **"Why merchants leave a platform" names
the features whose absence is fatal** — which is exactly the have-to tier, arrived at from the
opposite direction.

The shopper question is the one where opinion is worst and research is best. Faceted browsing is our
shop's primary navigation, and there is real usability research on how shoppers expect filters to
behave. That evidence should beat anyone's intuition, including ours.

## Evidence discipline

Same convention as the sibling documents, and it matters more here because the raw material is
opinion:

- A single forum comment is **not** a finding. Claims are marked by strength: research with
  methodology, multiple independent sources, single source, or anecdote.
- **Complaints have version numbers.** "Sylius is hard to upgrade" may be a statement about 1.x that
  2.x fixed. A dated complaint about a fixed problem is worse than no complaint, because it feels
  like evidence.
- Statistics need a named source and a year, or they are folklore. Abandoned-cart percentages in
  particular circulate endlessly without provenance.
- Absence of evidence gets recorded as absence, not filled in with something plausible.

## Findings

Per-audience findings follow as the research completes, each ending with what it should change about
our plan — or an explicit note that it changes nothing, which is also a result.
