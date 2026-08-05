# Listener ordering

Applies to both mechanisms in [pipeline-hooks.md](pipeline-hooks.md): the four pipeline stages, and
notification-event listeners when those arrive.

## The problem with numeric priority

Symfony orders listeners by an integer, highest first. `priority: 15` is the canonical form and it
is the wrong abstraction, for reasons that compound:

- **The number is meaningless alone.** `15` says nothing. What the author meant was "after the
  visibility filter" — and that intent is discarded at the moment of writing.
- **Collisions are silent.** Two plugins both pick `10`; order becomes registration order, which
  under internal-plugins-only depends on nothing visible.
- **Insertion forces renumbering.** Something must go between `10` and `11`. Now every neighbour is
  renegotiated, and the numbers still say nothing.
- **The constraint is unenforced.** If the listener you meant to follow moves to `20`, nothing
  breaks loudly. It silently runs in the wrong order and produces wrong output.
- **It cannot express "this must not happen".** A cycle — A after B, B after A — is a real
  contradiction. With integers it is not detectable; someone just picks numbers and one of the two
  intents is silently lost.

Every one of these is a symptom of encoding an *ordering* as a *coordinate*.

## What we do instead

Listeners declare **relative constraints** against named listeners, and the ordering is derived:

```php
#[AsPipelineListener(
    stage: Stage::Resolve,
    name: 'b2b.visibility_filter',
    after: 'core.criteria_defaults',
    before: 'search.query_translation',
)]
```

Every listener has a **stable name**. That name is the contract other listeners refer to; the class
name is not, because renaming a class should not break a third party's ordering.

`after` and `before` accept one name or several. Omitting both means "no constraint" — the listener
runs anywhere, which for most listeners is the honest answer and better than inventing a number.

### How it resolves

A **topological sort** at container-compile time:

1. Collect all listeners for a stage with their declared constraints.
2. Build a dependency graph — `after: X` is an edge X → this.
3. Sort. Detect cycles.
4. Emit the resulting order as the integers Symfony's dispatcher wants.

The last step matters: **we do not replace Symfony's dispatcher.** It keeps its integer priorities
and its `krsort`; we compute the integers instead of asking a human to. Deriving them at compile
time means no per-request sorting cost, and worker mode makes that especially worth having —
resolving order once per boot rather than per request.

### What becomes an error

These are the payoff. All are compile-time failures, not runtime surprises:

- **A cycle.** "A after B, B after A" is a contradiction; the build fails naming both.
- **A constraint against an unknown name.** `after: 'typo.listener'` fails rather than being
  silently ignored — which is what an unresolvable numeric intent does today.
- **Ambiguity, if we choose.** Two listeners with no ordering between them and no constraint could
  be flagged. Probably too strict as a default: most pairs genuinely do not care, and forcing
  declarations between them would be noise. Worth having available for stages where order is known
  to matter.

The deleted-listener case deserves care. If `core.criteria_defaults` is removed and something
declares `after` it, failing the build is right for internal plugins — it surfaces immediately.
Whether that stays right if third-party plugins ever return is a question for that decision, not
this one.

## Anchors

Pure relative ordering has a gap: a listener that must run *first*, before anything not yet
written, has nothing to name. Named anchor points fix that — stable identities that exist to be
referred to:

```
Stage::Resolve
    ├─ @start        ← anchor
    ├─ core.criteria_defaults
    ├─ …
    └─ @end          ← anchor
```

`before: '@start'` is then a real, checkable statement. Anchors are part of the pipeline's public
contract and change only deliberately.

## Cost, honestly

**More to write.** `after: 'core.criteria_defaults'` is longer than `priority: 10` — but it is
longer because it says what was meant. The numeric version was not simpler, only shorter.

**Names are a contract.** Once `core.criteria_defaults` is referenced, renaming it is a breaking
change. That is a real constraint, and it is the same one that makes the mechanism work: the name
is stable precisely so it can be depended on.

**A build-time component to maintain** — the compiler pass doing the sort. Small, but ours.

**Under-constraint is still possible.** Nothing forces a listener to declare anything, so two
listeners can still end up in arbitrary relative order. The difference from numeric priority is
that the order is now *arbitrary and admitted*, rather than *arbitrary and disguised as 15*.

## Not decided

- **Whether ordering is per-stage or global.** Per-stage is simpler and probably right — a Resolve
  listener has no business ordering itself against a Render listener. But a plugin contributing to
  several stages may want to express "my whole contribution after theirs".
- **Whether notification events use the same mechanism.** They should, for consistency, but their
  ordering matters far less: fire-and-forget listeners that cannot alter the outcome mostly do not
  care who ran first. Revisit at P2 rather than building for it now.
- **Naming convention.** `vendor.thing` reads well and matches the dotted service IDs used
  elsewhere in this project. Not fixed yet.
