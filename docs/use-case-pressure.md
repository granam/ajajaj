# Where the use cases press on this core

The companion to [use-cases.md](use-cases.md). That document is the breadth — sixty-odd cases
ranked and sourced. This one takes the ones that press hardest on **seams that exist in `src/`
today**, and works out what would actually have to change.

The distinction matters because most of the exotic catalogue is irrelevant here: this core will
never rent equipment or sell seats. Those cases are worth keeping anyway, but only as *tests* —
they isolate a structural break, and a seam that can absorb the break can absorb the milder
version of it we will genuinely meet. A rental proves whether `AvailabilityResolver` can answer a
time question; the answer decides whether pre-orders with a promised date will work.

**Method, and its limit.** Each finding names the file and interface it lands on, states what
breaks, and proposes the smallest change that would hold. Every one was checked against the code
rather than against the docs describing the code — twice they disagreed, and both are noted.
Nothing here is a decision; the decisions in CLAUDE.md were reached from evidence and this
document does not overturn them by assertion. Where a finding contradicts one, it says so plainly
and gives the evidence, which is what `docs/` is for.

**The regulatory sweep has since returned**, and its findings are analysed as finding 9 and
folded into the catalogue's Part 4. It added one high-severity finding and confirmed the shape of
two others.

**Timing is the reason this is worth reading now.** `docs/priorities.md` puts Order at #11 and
Cart + Checkout at #13, both P2, both unbuilt. Six of the eight findings below are about code
nobody has written. That is the cheapest possible moment to hear them, and it will not recur.

---

## The one-sentence version

| # | Finding | Lands on | Severity |
|---|---|---|---|
| 1 | A cart line cannot hold a price without becoming a second price authority | `PriceResolver`, cart (unbuilt) | **high** |
| 2 | A cart-level discount has three defensible apportionments, and they disagree on refunds and VAT | cart, order (unbuilt) | **high** |
| 3 | A negotiated price is a fact, not a rule — no resolver can host it | `PriceResolver`, `PriceContext` | **high** |
| 4 | A bundle's stock is derived, which the variant rule forbids by construction | `ProductVariant`, `AvailabilityResolver` | **high** — already required |
| 5 | `AvailabilityResolver` cannot be asked a question about time or a buyer | `AvailabilityResolver` | medium |
| 6 | Three recent cores deleted the order state machine; ours is unwritten | order (unbuilt) | medium |
| 7 | `PipelineContext` is read-only by construction, and writes need the same seam | `PipelineContext`, `PipelineStage` | medium |
| 8 | Every surveyed core has a metadata escape hatch; this one has none | all entities | low — but decide deliberately |
| 9 | The Omnibus reference price needs retained price history, which nothing keeps | `ResolvedPrice`, pricing | **high** — legal |

---

## 1. A cart line cannot hold a price without becoming a second price authority

**Lands on:** `src/Pricing/Price/PriceResolver.php`, and the cart that does not exist yet.

`PriceResolver`'s docblock is unusually strong about its own authority, and the rule is repeated
in CLAUDE.md:

> **This is the authority, so a filter must never read the column instead.** The variant's own
> amount is an input here, not the answer.

That rule was written about *filtering*, and it is right. But a cart line has the same shape as a
filter reading the column: it holds a number that came from somewhere, and every later read either
trusts it or re-resolves. **Both options break something**, which is why this is a design question
and not an implementation detail:

- **Re-resolve on every read.** The price moves under the customer between adding to the cart and
  paying. A lapsed promotion silently raises the total at the payment step.
- **Snapshot at add-time.** The line honours a price the resolver no longer gives — an expired
  price-list row, a promotion that ended, a currency the variant is no longer priced in. Medusa
  shipped exactly this: cart lines kept full price while the storefront showed the price-list
  price, because the cart never re-resolved `customer_group_ids` [medusajs/medusa#10490].

Every core surveyed snapshots, and denormalises product data onto the line as well [read,
`reference/medusa`, `reference/spree`]. That is almost certainly right — a cart must be stable
enough to pay for. But it means **the cart holds prices the resolver did not produce**, and the
project has no rule covering that, only a rule for filters.

**The smallest change that holds:** state the rule for writes as explicitly as the filtering rule
is stated for reads. Something of the shape *a cart line stores the resolved price plus the
context that produced it, and a re-resolve is a deliberate, observable event (recalculation) rather
than an accident of which code path read the line.* Shopware's order editing is the extreme,
principled version — it rebuilds a `Cart` from the order and re-runs the whole calculation
pipeline rather than patching fields [read, `reference/shopware`].

**Why it cannot wait for the cart to exist:** the alternative is that the first cart implementation
decides it by accident, and the decision then hides inside whichever method happened to call the
resolver.

---

## 2. Discount apportionment: three defensible answers that disagree

**Lands on:** cart and order, both unbuilt. **The highest-leverage finding in the research.**

commercetools names three algorithms for pushing a cart-level discount down to lines, and they
produce different per-line numbers from the same discount [read, docs.commercetools.com]:

| Algorithm | Rule |
|---|---|
| Proportionate | `(line total ÷ cart total) × discount`, rounded per line |
| Even | discount ÷ eligible lines, flat, with remainder handling |
| Individual | the **whole** discount applied to every eligible line, floored at zero |

This looks like presentation and is not. The apportioned share is what a **partial refund** pays
back, and what the **VAT base** of each line is. In a mixed-rate cart — cosmetics at 21% beside a
book at 10%, or any EU shop after a rate change — the choice changes the total tax collected. Get
it wrong in one direction and a customer returning one line of a discounted order is overpaid; in
the other, underpaid.

**Vendure is the only core that names the resulting ambiguity in its public API**, and the naming
is the part worth stealing: `discountedUnitPrice` carries item-level discounts only and is safe to
show a customer; `proratedUnitPrice` includes the distributed share of order-level discounts and
is documented as *"the true economic value... used in tax and refund calculations"* [read,
`reference/vendure`]. Two numbers, one stated reason to diverge. Cores that do not name it leave
each caller to pick one by accident — and the two callers that matter are the customer-facing
total and the refund calculation.

Spree implements proportionate distribution with a largest-remainder algorithm in cents, so the
shares sum exactly to the discount and no rounding cent is lost or invented [read,
`reference/spree`]. That detail is not optional: naive per-line rounding of a proportionate split
does not sum to the discount, and the difference lands in the tax base.

**The smallest change that holds:** decide the algorithm before the first discount exists, record
it with its reason, and carry both numbers on the line the way Vendure does — because the moment
one number serves both the customer display and the refund, the ambiguity is unrecoverable.

**Interaction to settle at the same time, since it is the same machinery:** free-shipping
thresholds. Shopify computes against the post-discount total [search]; pre-discount protects
margin but drops customers below a threshold they thought they had cleared. There is no universal
convention, so it must be a stated decision. commercetools separately warns against combining a
shipping-target discount with a free-shipping-above rule at all, the interaction being undefined
[read, same].

---

## 3. A negotiated price is a fact, not a rule

**Lands on:** `src/Pricing/Price/PriceResolver.php`, `src/Pricing/Price/PriceContext.php`.

`PriceResolver`'s docblock draws its seam deliberately and states the test for it:

> Everything the eventual model needs (price lists, quantity tiers, promotion stacking, currency
> conversion) is an implementation detail *behind* this, not a parameter on it. If a new dimension
> ever forces this signature to change, the seam was drawn in the wrong place — add it to
> PriceContext instead.

That test is well-chosen, and B2B quoting fails it in a way adding a dimension does not fix.
`PriceContext` carries currency, customer group, country and an instant — all **properties of the
request**, from which a price can be *computed*. A quoted price is not computed from anything: it
is a number a salesperson agreed with a buyer, valid for that buyer's next order. There is no
input to add, because the price is not a function of the inputs.

**The market evidence is unusually strong.** Shopify's app store carries a sub-subcategory
`pricing-quotes` with **188 apps** [read, apps.shopify.com], every one rebuilding the same missing
machinery: hide the price, request a quote, counter-offer, convert to an order. 188 independent
implementations of one state machine is what happens when a data model has no state meaning *the
price is not final yet*. commercetools and Sylius both model `Quote` as a distinct resource that
converts into an Order [search], and Sylius charges for it.

**How every platform that solves it actually solves it:** the agreed number is **copied into the
order**, bypassing the resolver entirely. That is the finding — not "add a quote dimension to
`PriceContext`" but "an order line's price may originate outside the pricing module, and the model
must say so."

**Why this matters here specifically, and now.** Velkoobchod is confirmed live on the shop being
replaced (`shop-addons.md`), so B2B is a migration requirement rather than a future
ambition. Group price lists *are* a resolver concern and fit the seam perfectly. Negotiated
per-customer prices are not, and the two are easy to conflate while B2B is still a single word on
a roadmap.

**Same shape, worth noting together:** weight-priced goods and auctions fail the same test from
other directions — a price that is not known until after picking, and a price that is the maximum
of a mutable set. All three are the break *price is not resolvable at browse time*, and one answer
covers them: **a line may carry a price the pricing module did not produce, and must record where
it came from.**

---

## 4. A bundle's stock is derived — which the variant rule forbids

**Lands on:** `src/Catalogue/Entity/ProductVariant.php`,
`src/Stock/Availability/AvailabilityResolver.php`. **Already required, not hypothetical.**

The README names gift sets as a live requirement of the shop. `docs/product-model.md` records that
the audit found gift sets sold as **ordinary products with their own codes**, not compositions —
and `shoptet-audit.md` still lists their composition as unaudited. So the current model is correct
for what was observed, and the risk is that the observation was of a workaround.

The rule under pressure is the one in the decisions table: *price and stock live on the variant,
never the product*. For a bundle, stock is `min(component availability ÷ required quantity)` — a
computed value over **other variants'** facts. It is not a fact about this variant at all, so a
column holding it drifts out of true the moment any component sells separately. Shopware shipped
precisely that bug: bundle price and stock taken from whichever variant happened to be first in an
unsorted collection [search].

**No core among the eight ships bundles in its base model.** Unanimous [read, `reference/`].
WooCommerce's grouped product is a non-purchasable navigation wrapper; Shopware's nested
`LineItem.children` is the closest construct and is not a product type; Medusa's
`required_quantity` is a same-item multiplier, not a kit. Every one leaves it to a plugin.

**commercetools' shipped pattern is the one to study**, because it solves the double-role
honestly [read, docs.commercetools.com]: adding a bundle to a cart creates **one priced line for
the bundle** with `inventoryMode: None`, **plus a zero-priced line per component** whose only job
is stock tracking. The components exist twice, deliberately — once as the commercial thing, once
as the accounting thing.

**Why this is the best first test for this core.** It is required, it is small, and it lands on the
single most load-bearing decision in the catalogue. If a gift set can be expressed without either
(a) putting a derived number in a variant column or (b) special-casing bundles inside
`AvailabilityResolver`, the seam is real. If it cannot, that is worth knowing before Order is
built on top of it.

**A note on where it must not go.** The tempting fix is a `BundleAvailabilityResolver` that
recurses into components. That works and is probably right — but it must return `Availability`,
never a quantity, or it quietly answers the question `AvailabilityResolver` documents itself as
unable to answer.

---

## 5. `AvailabilityResolver` cannot be asked about time or about the buyer

**Lands on:** `src/Stock/Availability/AvailabilityResolver.php`.

The interface is `resolve(ProductVariant $variant): Availability` — one argument, four possible
answers. Its docblock defends the *absence of quantity* carefully and convincingly, and that
defence is not what is in question here. What is missing is different: there is **no context
parameter at all**, so the resolver cannot be asked a question whose answer depends on anything
but the variant.

Four cases in the catalogue need exactly that:

| Case | The question | Why four enum cases cannot answer it |
|---|---|---|
| Rental | free 10–14 July? | availability is an interval, not a state |
| Delivery slots | in stock when Thursday's van is picked? | the instant is the customer's, not now |
| Age-restricted | may *this buyer* buy it? | depends on the buyer, not the variant |
| Cross-border | shippable *to this address*? | depends on the destination |

Compare `PriceResolver`, which took the opposite decision and took it for a stated reason:
`PriceContext` exists *"so that adding a pricing dimension is not a signature change across every
caller"*, and carries dimensions the P0 implementation ignores on purpose. `AvailabilityResolver`
has no equivalent, so any new dimension **is** a signature change across every caller — which is
the cost `PriceContext` was created to avoid.

**This is a genuine asymmetry between two sibling seams, and I could not find a document arguing
for it.** It may well be deliberate: P0 availability really is a property of the variant alone, and
inventing a context nobody fills is speculative generality. But the asymmetry is worth making a
decision rather than an accident, because it is cheap now and a signature change later.

**Related, and already visible:** delivery slots make the instant a *customer-chosen future*
value, not `now`. Ocado re-runs availability against the selected slot precisely so a customer is
only shown what will be in stock when the order is picked [search]. `docs/projection.md` already
settles that a validity window is evaluated at read time with the instant bound as a parameter —
the same shape — but the instant currently comes from the clock, and this would make it come from
the request.

---

## 6. Three recent cores deleted the order state machine

**Lands on:** the order model, unbuilt (`docs/priorities.md` #11).

This is the finding most likely to be genuinely useful, because the code does not exist yet and
the evidence is unanimous among the newest sources:

| Core | What it does | Evidence |
|---|---|---|
| Spree 6.0 | **Removed** it. `draft/placed/canceled` plus independent `payment_status`, `fulfillment_status` | [read, `reference/spree`] — their own notes say "Order state machine removed" |
| Medusa v2 | Coarse `OrderStatus`; payment and fulfilment status **not stored**, resolved at read time | [read, `reference/medusa`] |
| Saleor | Three parallel enums — fulfilment × authorize × charge — gated in application code | [read, `reference/saleor`] |
| Sylius | Four cascading winzou machines on one `Order` | [read, `reference/sylius`] |
| Shopware | A reusable engine, three separate named graphs per order | [read, `reference/shopware`] |

Three independent rewrites converged *away* from the single-graph model, and toward independent
status axes. That is not proof they are right, but it is the strongest signal available about
which shape survives contact with real orders.

**The case that decides it is the chargeback.** A dispute can arrive after an order is fulfilled,
returned and refunded — after the fulfilment axis reached what looks like a terminal state. No
surveyed core models it as an order transition; it is payment-layer, arrives by webhook, and needs
a human to approve resumption [search, docs.stripe.com]. **A design in which "terminal" means
"nothing further can happen" cannot receive it**, and the only way to keep both terminality and
the chargeback is for payment and fulfilment to be genuinely independent axes rather than states
of one graph.

Partial fulfilment says the same thing more mildly: "three of five lines shipped" is not a state
of an order, and Shopify needed a separate `FulfillmentOrder` resource — one that **splits
recursively** when partially fulfilled — rather than a field on Order [search, shopify.dev].

**One caution against over-reading this.** `docs/listener-ordering.md` rejects numeric priority for
listeners and this core is deliberately explicit about ordering. Independent status axes are *less*
explicit than one graph: nothing enforces that `refunded` cannot precede `paid` except the code
that checks. Saleor pays exactly that price, gating transitions in application code
(`can_cancel()`, `can_capture()`) rather than in a machine [read]. The finding is that one graph is
the wrong shape, not that constraints are unnecessary.

---

## 7. `PipelineContext` is read-shaped, and writes need the same seam

**Lands on:** `src/Pipeline/PipelineContext.php`, `src/Pipeline/PipelineStage.php`.

The four stages — Resolve, Build, Fetch, Render — describe a **read**. `PipelineContext` carries
criteria, locale, currency, matches and resources; every field is about answering a query. The
`write-api` branch is live now, and none of these stages fits creating a product, let alone placing
an order.

This is not a defect: `docs/pipeline-hooks.md` is explicit that the pipeline is the request as it
already exists for `GET /products`, and that naming the stages is what makes it extensible. But the
document's own justification for hooks — *"a B2B plugin restricting a customer group to part of the
catalogue"* — has an exact write-side twin that has nowhere to attach: **a plugin that must veto or
alter a write**. Validating a quantity against a credit limit, refusing a sale to an unverified
buyer, injecting a deposit line, recording a disclosure.

**Two findings from the survey bear on how to build it:**

Saleor arrived independently at this core's own hooks-versus-events split, and its shape is worth
knowing: `BasePlugin` hooks are synchronous, in-process and **return values** — required precisely
for payment and tax, where the answer changes the outcome — while webhooks are async and
fire-and-forget, and it is deprecating overlapping lifecycle hooks in favour of webhooks *where a
return value is not needed* [read, `reference/saleor`]. That is `docs/pipeline-hooks.md`'s table,
reached by a different route, and it is external validation worth citing there.

Medusa's `OrderChange`/`OrderChangeAction` is the two-phase shape a write pipeline wants: actions
are **proposed** with a verb, details and an ordering, then confirmed or declined as a unit, and
the live order is never mutated until confirmation [read, `reference/medusa`]. A write pipeline
whose stages propose rather than mutate gets veto for free — which the current read pipeline, where
hooks mutate the context in place, does not need and a write pipeline does.

---

## 8. Every surveyed core has a metadata escape hatch; this one has none

**Lands on:** every entity. **Lowest severity, listed because the unanimity is striking.**

All eight cores have a pressure-release valve for data the schema did not anticipate [read,
`reference/`]:

| Core | Mechanism | Structure |
|---|---|---|
| Medusa | `metadata: json` on ~80 models, identical syntax | none |
| Saleor | `ModelWithMetadata` mixin, public/private pair, GIN-indexed | none |
| Shopware | `CustomFields` on 83 entity definitions, with DAL accessors so it stays filterable | none, but queryable |
| Vendure | `customFields`, declared in config, **type-generated** | typed |
| Sylius | typed EAV — a column per type, plus `json` as last resort | typed |
| Spree | three tiers, including a typed `Metafield` STI system | typed |
| WooCommerce | post meta / HPOS tables | none |

ajajaj has none of these. That is consistent with its philosophy — code sequences were **declared
and migrated** rather than filtered away, and `docs/core-code-study.md` already reaches a verdict
for the catalogue: a `jsonb` metadata column with a GIN index for arbitrary plugin data, plus real
columns for anything filtered or sorted. Two tiers, Saleor's shape for the loose half.

The finding is only that **none of the eight avoided needing one**, so the question is when rather
than whether — and that the typed end of the spectrum (Sylius, Spree, Vendure) is where this
project's instincts already sit.

One detail worth carrying, because it is the kind of thing found only by reading the code: Saleor
**opted `Checkout` out** of its own universal metadata mixin, moving it to a separate one-to-one
model to avoid a `select_for_update` locking conflict during checkout completion [read,
`reference/saleor`]. A core un-bending its own generic mechanism at the one point of highest
contention, for a named reason.

---

## 9. The Omnibus reference price needs history nothing retains

**Lands on:** `src/Pricing/Price/ResolvedPrice.php`, and the pricing module generally.
**The only finding here whose consequence is legal rather than architectural.**

`ResolvedPrice` carries `originalGross`, documented as *"what this price replaced, when a promotion
or group price applies"* — and it is the right field for a struck-through price. It is **not** the
Omnibus reference price, and the difference is not a detail.

Article 6a of 98/6/EC — Czech **§12a of zákon č. 634/1992 Sb.** since 6 January 2023, German
**§11 PAngV** — requires that announcing a reduction display **the lowest price applied in the
preceding 30 days** [read, coi.gov.cz; gesetze-im-internet.de]. That is a **minimum over a window**,
not the previous value. It cannot be derived from `originalGross`, because a single prior price
carries no information about the thirty days behind it.

**What it demands is a retained, append-only price history per variant per market** — the one piece
of data the current model has no place for. Three details make it more than a log:

- **The badge must be derived from the same computed value.** CJEU C-330/23 (Aldi Süd, 26 September
  2024) held that a percentage advertised beside a compliant reference price is not enough if the
  percentage was chosen independently [read via legal summary; judgment text not verified]. So the
  displayed "−30%" and the struck-through figure are two renderings of one computation, and
  `ResolvedPrice` today can produce them independently.
- **A discount sequence has continuity that resets.** An uninterrupted run of deepening markdowns
  stays anchored to the price before the first; any gap or increase starts a fresh baseline [read,
  ČOI]. Reconstructing that from raw history is fragile enough that an explicit discount episode is
  the better model.
- **Markets are independent regimes.** A reference price computed across CZ, PL and DE is wrong in
  all three — the same per-market dimension OSS VAT already forces.

**Why it fits the existing seams better than it first appears.** `docs/projection.md` already
settles that a validity window is **evaluated at read time, never projected away**, with the instant
bound as a parameter. The Omnibus reference is the same shape one step further: a value computed at
read time from a window of history, per market. The mechanism exists; the *history it would read* is
what does not.

**One question this raises and does not answer:** the rule is B2C-scoped — "offered to consumers".
Whether it binds a B2B price list shown to verified cosmeticians is genuinely unclear, because
sole-trader cosmeticians blur the line. Worth legal sign-off rather than an assumption, given
Velkoobchod is live.

**Two smaller regulatory findings that land on seams already discussed**, recorded so they are not
lost:

- **Batch tracking is #4 and #5 in mild, mandatory form.** Article 6(2) of Regulation 1223/2009
  makes verifying labelling and unexpired durability a **stock-intake gate**, and Article 7 requires
  three-year batch traceability [read, health.ec.europa.eu]. Two lots of one SKU carry different
  expiry dates, so availability becomes a set of identified lots rather than a count — the
  serialised-goods break, arriving through the front door rather than as an exotic vertical.
- **`buyerType` selects a body of law, not a set of constants.** §2158(1) NOZ scopes the entire
  conformity regime to consumers (*"Je-li kupujícím spotřebitel"*), and §1829 scopes withdrawal the
  same way [read, zakonyprolidi.cz]. A business buyer has neither. This lands on `docs/auth.md`'s
  settled separation of credentials from profiles, and argues that consumer-versus-business be a
  canonical fact rather than inferred from whether a VAT field is filled.

## What I would do about it

Ordered by cost-to-fix rising and by how soon the window closes:

1. **Decide discount apportionment before the first discount exists** (finding 2). Pure design,
   no code, and the alternative is discovering it through a wrong refund.
2. **Write the gift-set test** (finding 4). Already required, small, and it lands on the most
   load-bearing decision in the catalogue.
3. **Settle whether an order line may carry a price the pricing module did not produce** (findings
   1 and 3). One sentence in CLAUDE.md, and it decides B2B quoting, weight-priced goods and cart
   snapshots together.
4. **Choose the order status shape deliberately** (finding 6), with the chargeback as the test
   case rather than the happy path.
5. **Decide the `AvailabilityResolver` asymmetry** (finding 5) — a context parameter now, or a
   recorded decision that there will not be one.
6. **Start retaining price history now** (finding 9). It is append-only, it is small, and the
   thirty days it needs cannot be reconstructed retroactively — the only cost of starting late is
   that the first month of compliance is unprovable.
7. **Let the write API's shape answer finding 7** rather than designing a write pipeline in the
   abstract; the branch is live and will produce the real constraint.

Findings 5 and 8 could reasonably be closed as "decided, no" — the value is the record, not the
change.

## What this document does not know

- **Five regulatory facts could not be verified**, and two of them block code rather than merely
  informing it: **§29 of zákon č. 235/2004 Sb.** (the Czech invoice field list — every fetch was
  refused) drives the `Invoice` entity, and **Czech VAT rounding** including the 2025 cash-rounding
  rule was not reached at all, which money code depends on. The other three are in
  `use-cases.md` §4.8. Two further targets are **live legislation** rather than settled law: EET 2.0
  is mid-legislature and names e-commerce with pickup points, and German BNPL rules reportedly enter
  force around 20 November 2026.
- **Gift-set composition is still unaudited** (`shoptet-audit.md`), so finding 4 rests on the
  README's requirement rather than on observed data. If the shop's gift sets really are
  standalone products with their own stock, the finding weakens to a future concern.
- **No implementation was attempted.** Every "breaks" verdict is an argument from reading the
  interfaces, not from a failing test. The six tests proposed at the end of `use-cases.md` are how
  to find out which of these arguments is wrong — and given the specificity of some of the claims
  above, at least one probably is.
