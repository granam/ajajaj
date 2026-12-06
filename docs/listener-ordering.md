# Listener ordering

Applies to both mechanisms in [pipeline-hooks.md](pipeline-hooks.md): the four pipeline stages, and
notification-event listeners when those arrive — **and to service decoration**, which is ordered by
the same names through the same sort. See "Service decoration" below; the rule is not listener-only,
and reading it that way is what let `decoration_priority` back in once already.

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

## Service decoration

Symfony orders decorators of one service by `decoration_priority`, which is the integer this
document rejects, arrived at from the other direction: nobody chose it, it is simply what the
framework offers. So decorators declare position the same way listeners do, and
`OrderedDecoratorPass` emits the numbers.

```yaml
ajajaj.api.declared_query_parameter_open_api_factory:
    decorates: api_platform.openapi.factory
    tags:
        - { name: ajajaj.ordering.decorator, decorator: declared_parameters, after: [problem_schema] }
```

`decorator` is the stable name, deliberately not the service id — an id is a deployment detail a
shop may re-point, while the name is what another decorator's constraint says. `after` and `before`
mean what they mean for hooks: **call order**. `after: problem_schema` says this decorator's work
happens after that one's, so it is the *outer* one and sees the other's result.

Three things are worth knowing before touching this.

**The numbers run opposite to the reading most people arrive at.** Symfony wraps the *highest*
`decoration_priority` first, which makes it the *innermost* — so the outer decorator gets the lower
number. Nothing in the option's name says which end is which, and an inverted implementation looks
entirely correct. It is pinned by a test that compiles a real chain and asserts the resulting call
order, not by one that asserts the integers.

**An unknown target fails the build here, where the pipeline ignores it.** For hooks an absent name
is an uninstalled plugin, which is a normal configuration; for decorators there is no such case,
because every decorator of one service is compiled into one container. A name nothing declares is
therefore a typo, and ignoring it would restore precisely the silent arbitrary order this replaces.
`UnknownTargetPolicy` is the enum that makes each caller say which it means, so neither inherits the
other's answer by accident.

**Getting it wrong costs more here than for listeners.** A listener ordered wrongly usually still
runs. A decorator ordered wrongly can silently *discard* another's work, because each one rebuilds
and returns the object it was handed — the symptom being a missing member in a generated document,
which nothing fails on unless someone thought to assert it. That is what happened when a second
decorator of `api_platform.openapi.factory` arrived: neither declared a priority, so Symfony broke
the tie by definition order within one YAML file, and moving a block would have dropped whatever
the outer one had added.

The sort itself is shared. `Ajajaj\Ordering\RelativeOrderResolver` orders anything implementing
`RelativelyOrdered`, and both `HookOrderResolver` and the decorator pass adapt onto it — a second
topological sort would be a second place to get the cycle detection below wrong.

**A position inside a vendor's own chain is named by decorating the vendor decorator's id.**
API Platform builds its resource metadata from some twenty decorators of one service, each at a
hand-written priority, and none carries our tag. There is no decorator anchor, so
`EncodableFormatsResourceMetadataCollectionFactory` decorates
`api_platform.metadata.resource.metadata_collection_factory.formats` itself: it sits right
outside the factory whose output it needs, and no number is written. Decorating the chain's head
with the default priority 0 gives the same result today, but only because no vendor decorator
between 200 and the cache's -10 touches output formats. The cost is coupling to a vendor service
id, and a rename fails the container build. A second decorator of that same id would need the
tag again, as any two siblings do.


## Symfony event listeners

`kernel.event_listener` tags declare position by name, and `OrderedListenerPass` emits the
priorities. Symfony's dispatcher keeps its integers and its sort; what goes away is a human
choosing them.

```yaml
ajajaj.api.unsupported_format_exception_listener:
    tags:
        - { name: ajajaj.ordering.listener, listener: unsupported_format_exception, event: kernel.exception, before: [json_exception] }
```

That replaced `priority: 16` carrying the comment *"ahead of the renderer, which must see the
translated exception rather than the framework's"* — the intent in prose, the number in code, and
nothing tying them together. The renderer sat at `0` by omission rather than by declaration, so
giving it any positive priority for an unrelated reason would have inverted the order with no test
failing and nothing to grep for.

**Listeners are ordered per event.** The same name on two events is two graphs, not a collision:
most names mean nothing on more than one event, and a constraint can only address something that
runs alongside it.

**Ours are interleaved with the framework's, which decoration avoids.** A decorator chain
contains only decorators, and the one vendor chain we enter is entered by decorating a named
vendor decorator (above), so relative ordering can describe the rest of it; `kernel.request`
contains eight Symfony listeners around one of ours. That is the constraint that shapes the rest
of this section.

### Ordering against a listener we do not own

A framework listener has no name in our vocabulary — `RouterListener` is a class at priority 32
and nothing more. **An anchor gives it one.** `ListenerAnchor` records the name, the callable and
the priority, and `after: router` is then an ordinary constraint:

```yaml
ajajaj.api.content_negotiation_listener:
    tags:
        - { name: ajajaj.ordering.listener, listener: content_negotiation, event: kernel.request, after: [router] }
```

That constraint is real, and was previously unwritten: `ContentNegotiationListener` reads route
attributes, so it cannot run before the router populates them — and it did so only because the
default priority happened to be lower than 32.

**What keeps an anchor from being a second hard-coded number is that it is checked.** Its claim is
about *someone else's* configuration, so it can stop being true without anything here changing.
`ListenerAnchorsMatchDispatcherTest` asserts every anchor against the running dispatcher, so a
framework upgrade that moves a listener fails a test naming it, rather than silently reordering
ours around it.

Three rules follow from an anchor being a fixed point rather than a graph member:

- **An anchor is a ceiling, not a member.** It is stripped before the sort — left in, it would be
  refused as a name nothing declares — and read separately to decide where the block sits.
- **Both directions work, and neither is harder than the other.** `after: X` bounds the block from
  above and `before: Y` from below; one bound leaves the opposite direction open, so the block can
  be any size either way. This was refused for a while on the reasoning that raising a block needed
  a floor *and* a ceiling — it needs only the floor, exactly as lowering one needs only the ceiling.

  Only a **two-sided** constraint has finite room: a block named between two vendor listeners gets
  the integers between them, and nothing else. That is refused when it genuinely does not fit,
  naming both anchors — but the budget is the gap between two adjacent vendor priorities, so it
  takes an implausible number of listeners to exhaust. `after: router` plus `before: locale` gives
  15 usable integers, which is seven listeners at the current step.

  A pair the *wrong way round* — after the later listener and before the earlier one — is refused
  separately, and says so. It cannot hold at any block size, so reporting it as a crowding problem
  would send its author looking for a block that is too big when a single listener fails just as
  hard.
- **An anchored block hangs downwards from its ceiling; an unanchored one hangs upwards from
  `0`.** The two cases pull in opposite directions, and both arrangements were shipped wrong once
  — which is why they are written down rather than left to be re-derived.

  Anchored, the *head* starts just below the anchor and the block descends. Numbering from the
  tail instead lets the block grow *through* the listener every member declared it runs after: two
  listeners put the head at the anchor's own priority, three put it above. Symfony breaks a
  priority tie by registration order, so the first symptom is not a wrong order but a
  nondeterministic one.

  Unanchored, the *tail* lands on `0`, where an undeclared listener would have sat. Numbering from
  the head instead pushes the block under every vendor listener that also defaulted; an earlier
  revision emitted `-2`/`-4` and moved Symfony's own exception logger ahead of both of ours.

  Floored, the *tail* has to clear the floor, so the head rises with the block's size — the mirror
  of the anchored case.

  Both mistakes are invisible in the relative order of our own listeners, and the anchored one is
  invisible entirely while only a single listener is anchored — which is the situation today.

### An explicit priority is still available, and core does not use it

A shop building on this core can always write a plain `kernel.event_listener` tag with a number.
Sometimes that genuinely is the clearest thing — a listener that must sit at a specific point in a
vendor sequence nobody has anchored.

What is *not* allowed is declaring both on one service: `ajajaj.ordering.listener` plus a
`priority` fails the build, because this pass emits the priority and the two cannot both hold.
Silently letting the declared position win over the written number would be worse than either.

Core itself uses anchors only. A number in our own config is the thing this document exists to
remove, and "except where it is awkward" is how it comes back.


## Anchors

Two things wear this name, and only one is built. The section above covers **anchors for
listeners we do not own**, which exist: a name and a known priority for a framework listener, so
ours can be ordered against it. What follows is the *pipeline's* anchor idea, which is not built.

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

## Vendure built this, and its bugs are our specification

From [core-code-study.md](core-code-study.md): **Vendure already implements `before`/`after` relative
ordering** with listener ids. The idea is reachable — but its resolver is a *recursive insert*, not a
topological sort, and it fails in exactly the two places this document already called load-bearing:

- **Cycle detection checks only the direct reciprocal pair.** A three-node cycle — A after B, B after
  C, C after A — is not detected, and the recursion runs until the stack overflows.
- **Unknown targets are silently ignored.** A typo in `after:` degrades to arbitrary order with no
  error at all.
- Ordering is recomputed on every registration, which is O(n²) and depends on registration order.

So the two "what becomes an error" rules above are not polish; they are the difference between this
mechanism working and failing silently. **Kahn's algorithm or DFS colouring for full cycle
detection**, and **fail the build on an unknown target**.

The best argument *for* this whole approach also came out of that reading — from Shopware's numeric
system. A listing processor is tagged `priority: 1000` with the comment *"priority needs to be higher
than of all other processors to make custom filters passed in compressed criteria to work"*. That is
a real dependency, expressed as a magic number, documented in a comment where nothing can check it.
It is precisely the failure this design exists to prevent.

## Compile-time ordering and runtime activation are independent

This looked like a conflict — resolving order at compile time appears to require knowing which
plugins are enabled, while the README requires toggling them on a running shop. It is not.

**Compile the whole graph including inactive listeners, freeze the order, and gate execution at
runtime with a small activation register.** Activation removes elements from a fixed sequence; it
never reshuffles it. Cycles and unknown targets still fail the build, because the sort sees every
listener whether or not it is currently on.

Sorting only the *active* set would be worse in a non-obvious way: enabling one plugin could change
the relative order of two others, and a cycle would stay invisible until the right combination of
plugins happened to be enabled together.

See [determinism-and-activation.md](determinism-and-activation.md), which also introduces `requires:`
for the case `after:` does not cover — a listener that must *not* run when its target is inactive, as
opposed to one that merely has nothing to follow.

## Not decided

- **Whether ordering is per-stage or global.** Per-stage is simpler and probably right — a Resolve
  listener has no business ordering itself against a Render listener. But a plugin contributing to
  several stages may want to express "my whole contribution after theirs".
- **Whether notification events use the same mechanism.** They should, for consistency, but their
  ordering matters far less: fire-and-forget listeners that cannot alter the outcome mostly do not
  care who ran first. Revisit at P2 rather than building for it now.
- **Naming convention.** Settled by use rather than by argument, and worth stating because the
  two shipped mechanisms agree: decorators and listeners both use a bare snake_case name
  (`problem_schema`, `json_exception`), not the dotted `vendor.thing` this once proposed. A name
  is scoped to its graph — one decorated service, one event — so the dotted prefix would be
  disambiguating against things that can never collide with it, while the service id beside it
  already carries the module. Revisit if third-party plugins ever land, where a prefix earns its
  keep.
