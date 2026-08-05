# Pipeline hooks

The word "events" was covering two mechanisms that are not the same thing. Separating them
resolves an apparent contradiction in `priorities.md` — that the event contract cannot be designed
until P2, while plugins obviously need somewhere to attach from the first endpoint.

## Two mechanisms, not one

| | **Notification events** | **Pipeline hooks** |
|---|---|---|
| Tense | Past — *it happened* | Present — *it is happening* |
| Timing | Fire-and-forget, may be async | Synchronous, inline in the request |
| Listener may change the outcome | **No** | **Yes — that is the point** |
| Failure of a listener | Must not fail the request | May fail the request |
| Consumers | Outsiders: e-mail marketing and recommendation services, webhooks | Us: plugins altering behaviour |
| Example | `order.placed`, `cart.abandoned` | "narrow this query", "add a field to this response" |
| Needs Order | **Yes** → P2 | **No** → P0 |

Conflating them produces the worst of both: a bus whose listeners can silently break requests, or
hooks that cannot actually change anything and are therefore useless for extension.

**Both are needed. Only the second is needed now.** A bare product-list endpoint already runs a
full request pipeline; it just has no lifecycle to report.

## The pipeline

Four stages, each with a hook. This is the request as it already exists for `GET /products` —
naming the stages is what makes it extensible, not adding machinery to it.

```
 request
    │
    ├─▶ 1. RESOLVE     what is being asked for
    │                  criteria: filters, sort, pagination, locale, currency
    │                  hook: add/rewrite/reject criteria
    │
    ├─▶ 2. BUILD       how it will be fetched
    │                  a query object, not yet executed
    │                  hook: add conditions, joins, ordering
    │
    ├─▶ 3. FETCH       what came back
    │                  the result set
    │                  hook: filter, enrich, reorder, annotate
    │
    └─▶ 4. RENDER      what will be sent
                       the response payload, before serialisation
                       hook: add/remove/reshape fields
 response
```

Each stage takes a mutable object, lets listeners modify it, and passes it on. The stages are
deliberately coarse — four places to hook, not forty.

### Why these four

They are the points where a plugin has something distinct to say, and where the data has a shape
worth handing over:

- **Resolve** — before anything is fetched. A B2B plugin restricting a customer group to part of
  the catalogue belongs here: cheapest place to narrow, and it cannot be bypassed downstream.
- **Build** — the query exists but has not run. Adding a condition here is one query; doing the
  same work at Fetch means over-fetching and filtering in PHP.
- **Fetch** — results exist. Enrichment that needs a second source (stock from elsewhere, a
  computed price) goes here because it needs the identities that only exist after the query ran.
- **Render** — shape of the output, independent of where the data came from. A plugin adding a
  field to the JSON should not have to know whether it came from the database.

The Resolve/Build split is the one worth defending. They look adjacent but differ in *vocabulary*:
Resolve speaks the API's language (`?brand=acme`), Build speaks the persistence layer's. Keeping
them apart is what lets a plugin add an API filter without knowing the schema — and lets the
persistence layer change without breaking every plugin.

## Design constraints

**Stage objects are mutable; the pipeline is not.** Listeners change the criteria, the query, the
results, the payload. They do not add stages, reorder them, or skip them. Extensibility lives in
what flows through, not in the shape of the flow.

**No leaking Doctrine into Resolve or Render.** Build is the only stage that names a query builder.
If a plugin has to construct DQL to add an API filter, the abstraction has failed and every plugin
becomes coupled to the schema.

**Ordering is relative, not numeric.** Listeners declare `after:` / `before:` against named
listeners and the order is derived by topological sort at compile time — see
[listener-ordering.md](listener-ordering.md). Symfony's `priority: 15` encodes an ordering as a
coordinate: the number means nothing alone, collisions are silent, and the actual intent ("after
the visibility filter") is discarded. Unordered listeners are how WooCommerce's hook system becomes
unpredictable (`core-survey.md`); *arbitrarily* ordered ones are only better at hiding it.

**Worker mode makes listener state dangerous.** The README's worker-mode constraint applies with
full force: the kernel is resident, so a listener holding per-request state in a property or a
static leaks it into the next request. The survey already flagged this — *trusted does not mean
careful*. Stage objects must carry the state; listeners must be stateless.

**A hook that can reject must say why.** A Resolve listener refusing a criterion has to produce a
proper API error, not an empty result — otherwise "you may not filter by that" is indistinguishable
from "nothing matched".

## What this settles, and what it does not

**Settles:** plugins have somewhere to attach in P0, and the four attachment points are known.
`priorities.md` P0 item 2 — API conventions — should therefore be understood to include the
pipeline shape, since every endpoint is built on it.

**Does not settle:** how plugins *register* to these hooks, which is the unresolved runtime-
activation question from `core-survey.md`. That is orthogonal — the stages are the same whether
registration is compile-time or runtime. Worth noting the sequencing: **the pipeline can be
designed and built before that question is answered**, and doing so gives the plugin spike
something concrete to attach to rather than being purely hypothetical.

Also unsettled: whether write operations (product create/update) get the same four stages or a
different shape. They plausibly want validate/persist/react rather than resolve/build/fetch/render.
Not decided here — P0 is read-heavy and the write pipeline can follow the shape of real use.

## Open question worth resolving early

**Is `Fetch` one stage or two?** Enriching results from a second source and *filtering* results
after the query are different acts with different costs — filtering post-query means the pagination
count is already wrong. It may be that filtering is simply not allowed at Fetch, and belongs at
Resolve or Build where it can be counted correctly. Worth settling when the first real listener
exists rather than in the abstract.
