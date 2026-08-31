# What e-shops are actually used for

A catalogue of e-commerce use cases, from the ones every shop has to the ones that break a
conventional model — assembled to be **turned into test implementations** against this core, so
that its customizability is measured rather than asserted.

It is the fourth feature-scope source, and it points the other way from the first three.
`shoptet-audit.md` and `shop-addons.md` say what *this* shop does; `core-survey.md` says
what other cores *built*. This one asks what merchants **ask for and do not get** — which is the
only one of the four that can find a seam we have drawn in the wrong place before we build on it.

The companion document [use-case-pressure.md](use-case-pressure.md) takes the cases that bend
this core's actual seams and analyses them against the code. This one is the breadth; that one is
the depth.

## Evidence discipline

Same two strengths as `core-survey.md`, and the difference still matters when acting on any of it:

- **[read]** — the page was fetched and read, or the file was read on disk. Specifics are from it.
- **[search]** — from a search-result summary. Directionally reliable; re-read before deciding.

Marketplace and regulatory sources were consulted 2026-08-31. Where a source could not be
fetched, that is recorded as a gap rather than filled in from memory — three marketplaces
actively blocked fetching, and saying so is more useful than a plausible number.

**What is not here.** Anything the existing documents already settle. Merchant and developer
complaints are `what-people-say.md`; the eight cores' architecture is `core-code-study.md`. This
document cites those rather than restating them, and only records a finding where it is new.

## How to read a case

Each case names what it stresses and what it would cost, so it can be triaged rather than merely
admired:

- **Frequency** — how many shops need it. `universal` / `common` / `niche` / `exotic`.
- **Stresses** — which of this core's seams it lands on.
- **Verdict** — one of four, and the distinction is the point:
  - **fits** — the current seams express it; it needs implementation, not design.
  - **bends** — expressible, but only by paying a cost we should choose deliberately.
  - **breaks** — the current shape cannot express it; something must change first.
  - **plugin** — genuinely outside the core, and the core's job is only to have the seam.

A verdict is about *this* core's shape today, not about difficulty in general.

---

# Part 1 — The universal cases

Every shop has these. They are listed not because they are interesting but because they are where
under-specification is most expensive: each looks obvious and hides a sub-case that is commonly
got wrong.

## 1.1 Cart

| # | Case | Frequency | Verdict |
|---|---|---|---|
| 1 | Add to cart, change quantity, remove | universal | fits |
| 2 | **Guest cart merged into an account cart on login** | universal | breaks — no rule exists |
| 3 | Price changed between add and checkout | universal | breaks |
| 4 | Item went out of stock while in the cart | universal | breaks |
| 5 | Cart expiry and abandonment | common | fits |
| 6 | Saved carts, wishlists | common | plugin |

**Case 2 is not one rule, and the asymmetry is the trap.** Sylius's documented behaviour has two
different outcomes depending on state: a guest cart with items is **dropped** when the customer
already has a non-empty cart, but survives into an empty one [read,
docs.sylius.com/the-book/carts-and-orders/cart-flow]. Item-level merge (add the quantities),
cart-level merge (keep one, discard the other) and "guest wins only if the account cart is empty"
are three policies that look identical in any demo with one item in one cart, and differ the first
time a real customer has both. Sylius issue #19048 records the related regression where a *stale*
customer cart is resurrected after checkout has already completed [search].

**Cases 3 and 4 are the same question asked twice: is a cart line a snapshot or a live read?**
Neither answer is safe alone. Always re-resolve and the price changes under the customer between
cart and payment; never re-resolve and an expired price-list row, a lapsed promotion, or a
sold-out variant is honoured at checkout. Medusa shipped exactly this bug — cart lines kept full
price while the storefront showed the price-list price, because the cart did not re-resolve
`customer_group_ids` [search, medusajs/medusa#10490].

For this core the question is sharper than for most, because `PriceResolver` is *already* the sole
authority on price and a stored column is explicitly not the answer. A cart line holding a copied
number is a second price authority, which the filtering rule in CLAUDE.md forbids everywhere
else. **Whatever the cart stores, the rule that the resolver is authoritative has to survive it.**

Medusa's abort semantics are worth copying deliberately: if stock is gone at completion,
reservations are deleted, an authorised payment is cancelled, and the *whole* completion fails —
not a partial success that silently drops a line [search, docs.medusajs.com].

## 1.2 Checkout

| # | Case | Frequency | Verdict |
|---|---|---|---|
| 7 | Guest checkout | universal | fits |
| 8 | Separate delivery and billing address | universal | fits |
| 9 | **Payment method availability depends on the final total** | common | bends |
| 10 | Shipping method depends on cart contents (bulky, hazardous) | common | bends |
| 11 | Terms acceptance, recorded so it can be proved later | universal | breaks |
| 12 | Per-line delivery address | niche | breaks |

**Case 9 imposes an ordering constraint that is easy to get backwards.** Stripe's payment-method
rules are evaluated against the amount *including tax and discounts*, and some methods carry hard
platform limits — SEPA Direct Debit is capped below €10,000 — assessed in the presentment
currency after conversion [read, docs.stripe.com/payments/payment-method-rules]. So the available
payment methods cannot be computed until the cart is final, which means "show payment options"
strictly follows "resolve discounts and tax". A checkout that offers methods first and totals
second will occasionally offer one the customer cannot use.

**Case 11 is the first appearance of a pattern that recurs three times in this document.** Under
EU consumer law the seller bears return shipping cost *if they failed to disclose* that the
customer bears it (§4.3); reverse-charge VAT needs dated evidence that VIES was checked at the
time of sale (§4.2); terms acceptance needs the version that was accepted. All three are the same
mechanism — **record what was disclosed, to whom, when, and prove it later** — and building it
once is much cheaper than three bespoke answers. Nothing in the core does this today.

## 1.3 Order lifecycle

| # | Case | Frequency | Verdict |
|---|---|---|---|
| 13 | **Partial fulfilment** — some lines ship, others do not | common | breaks |
| 14 | Partial refund | common | breaks |
| 15 | Partial cancellation | common | breaks |
| 16 | Return / RMA | common | breaks |
| 17 | Exchange = return + new order, never an in-place swap | common | breaks |
| 18 | Re-order from history | common | fits |
| 19 | **Chargeback arriving after a terminal state** | common | breaks |
| 20 | Editing a placed order | common | breaks |

**The finding that matters most in this section is that a single `status` enum is the wrong
shape, and the three newest cores say so out loud.** Spree 6.0 *removed* its order state machine
outright — its own notes record "Order state machine removed" — replacing it with plain
`draft/placed/canceled` plus independent `payment_status` and `fulfillment_status` strings [read,
`reference/spree`]. Medusa v2 keeps a coarse `OrderStatus` and **does not store** payment or
fulfilment status at all, resolving them at read time from related records [read,
`reference/medusa`]. Saleor runs three parallel enums — fulfilment × authorize × charge — with
transitions gated in application code rather than by a state-machine library [read,
`reference/saleor`].

That is three independent rewrites converging against the older Sylius shape (four cascading
winzou machines on one `Order`) and against Vendure's single-graph config. **Since Order is P2 and
unbuilt here, this is a live decision rather than a retrospective**, and it is the single most
actionable finding in this document.

**Case 19 is why the axes must be independent rather than merely several.** A chargeback can
arrive after an order is fulfilled, returned and refunded — after the fulfilment axis has reached
what looks like a terminal state. None of the surveyed cores model it as an order transition at
all; it is payment-layer, arriving by webhook, and Adobe Commerce requires a human to approve
resumption [search, docs.stripe.com/disputes]. A design where "terminal" means "nothing further
can happen" cannot receive it.

**Case 20 has four distinct answers among the cores, and Medusa's is the most systematic.** Its
`OrderChange` carries a `change_type` (including a literal `edit`) and `OrderChangeAction` rows
holding verb, details, `applied` and ordering — a genuine two-phase commit where the live order is
never mutated until confirmation [read, `reference/medusa`]. Shopware instead versions the whole
entity, rebuilds a `Cart` from the order, re-runs the calculation pipeline and persists back —
editing as a full recalculation round-trip [read, `reference/shopware`]. Sylius has effectively no
post-placement edit path in core at all; `OrderItem::immutable` locks price and name once set
[read, `reference/sylius`].

## 1.4 Promotions and discounts — the richest area

| # | Case | Frequency | Verdict |
|---|---|---|---|
| 21 | Percentage or fixed amount off a line | universal | breaks |
| 22 | **Cart-level discount apportioned back to lines** | universal | breaks |
| 23 | Coupon vs automatic | universal | breaks |
| 24 | **Stacking, priority and exclusivity** | common | breaks |
| 25 | Buy X get Y | common | breaks |
| 26 | Quantity / tier breaks | common | breaks |
| 27 | Free shipping threshold interacting with a discount | universal | breaks |
| 28 | Per-customer usage limits, first-order-only | common | breaks |

**Case 22 is the highest-leverage single finding in this research, and it is invisible until a
refund happens.** commercetools names three apportionment algorithms that produce *different*
per-line results from the same cart-level discount [read,
docs.commercetools.com/api/projects/cartDiscounts]:

- **Proportionate** — each line gets `(line total ÷ cart total) × discount`, rounded per line.
- **Even** — the discount divided equally across eligible lines, with remainder handling.
- **Individual** — the *full* discount applied to every eligible line independently, floored at zero.

This is not presentation. The apportioned share decides **the refund amount when one line of a
discounted order is returned**, and **the VAT base per line** — so in a mixed-rate cart, the
choice of algorithm changes the total tax collected. Refund the full undiscounted line price and
the customer is overpaid; refund with no discount share and they are underpaid. Spree implements
the proportionate case with a largest-remainder algorithm in cents specifically so the shares sum
exactly to the discount [read, `reference/spree`].

**Vendure is the only core that names the resulting ambiguity in its own API**, and the
distinction is worth stealing: `discountedUnitPrice` carries item-level discounts only and is
safe to show a customer, while `proratedUnitPrice` includes the distributed share of order-level
discounts and is documented as "the true economic value... used in tax and refund calculations"
[read, `reference/vendure`]. Two different numbers, with a stated reason to diverge. Most cores do
not name the distinction at all, which means their callers pick one by accident.

**Case 24 splits the field, and the split is informative rather than a spectrum.** Shopware models
stacking with four independent knobs — `priority`, `exclusive`, `preventCombination` and a named
`exclusionIds` list [read, `reference/shopware`]. Spree 6.0 and Medusa v2, both recent rewrites,
model **no stacking priority at all**; Spree's code says so in a comment, that 6.0 is
winner-takes-all per competition group and stacking is 6.1's problem [read, `reference/spree`].
That is a genuine datapoint about how much of this surface is load-bearing versus inherited.

Ordering is not cosmetic either. Vendure's own documentation gives the canonical counter-example:
with "buy one get one free" and "10% off over $50", evaluating the percentage *before* the BOGO
lets a customer take 10% off an order that, after BOGO, no longer qualifies [search,
docs.vendure.io].

**Case 27 has no universal convention, so it must be a stated decision rather than an emergent
one.** Shopify computes the free-shipping threshold against the **post-discount** total [search];
computing against the pre-discount subtotal protects margin but drops customers below a threshold
they believed they had reached. commercetools separately warns against combining a shipping-target
discount with a free-shipping-above rule on the same cart, because the interaction is undefined
[read, same source].

**Case 28 needs an identity that survives guest checkout.** Vendure enforces per-customer coupon
limits for guests by matching on **email address** — so the same email is capped and two emails
are not, by design [search, docs.vendure.io]. "First order only" is not a primitive even there; it
is a custom condition querying prior completed orders, a much heavier dependency than a
percentage-off rule. Note this is the *same* email-as-identity convention that guest order-history
backfill needs (§1.7), and the two must agree or they diverge silently.

## 1.5 Tax

| # | Case | Frequency | Verdict |
|---|---|---|---|
| 29 | VAT-inclusive display for consumers, exclusive for B2B | universal | fits |
| 30 | **Per-line vs per-order rounding** | universal | bends |
| 31 | Tax on shipping, tax on a discount | universal | breaks |
| 32 | Inclusive/exclusive varying by the buyer's country | common | bends |

**Case 30 changes the total, not the presentation.** Shopify's worked example: line taxes of
1.0142, 1.0142 and 1.0156 rounded individually and summed give 3.05; summed first and rounded once
give 3.04 [read, community.shopify.dev]. Shopify confirmed there is **no setting** to switch back
to order-level rounding once a store is on its newer UK/EU engine, and merchants reported this
breaking reconciliation against accounting software that rounds once [read, same]. Shopify also
uses banker's rounding at line level for registration-based regions — a third variable beyond
"which level", where most implementations default to round-half-up [search].

`ResolvedPrice` already carries `basis` precisely because gross and net are not interchangeable
under rounding. Rounding *level* is the same class of decision one layer up, and is not yet
recorded anywhere.

## 1.6 Shipping

| # | Case | Frequency | Verdict |
|---|---|---|---|
| 33 | Zone and weight-based rates | universal | fits |
| 34 | **Pickup points chosen at checkout** (Zásilkovna, Balíkovna, PPL) | universal in CZ | breaks |
| 35 | **Cash on delivery** (dobírka) | universal in CZ | breaks |
| 36 | Volumetric weight rather than actual weight | common | bends |
| 37 | Multi-package and split shipment | common | breaks |

**Case 34 is not a shipping method with options — it is a live external lookup.** Packeta's
integration requires an API call at checkout listing only *currently available* points, and a
cached list is the named failure mode [search, globe.appfleece.com/carriers/packeta]. So the
choice is two nested decisions: is this carrier available for this cart, and then which of
thousands of live locations — the second not enumerable at order-creation time the way a flat-rate
method's options are. For a Czech shop this is not exotic; it is how most parcels move.

**Case 35 breaks the payment state machine's usual assumption.** With COD, payment is confirmed by
the *carrier*, asynchronously, after delivery — so an order sits payment-pending for the entire
shipping duration and is settled by a reconciliation file, not a gateway callback [search]. A
payment model built around gateway-first flows treats that as a stuck order.

**Case 36 needs a derived value, not a column.** Shopware rates on volumetric weight — `(L×W×H) ÷
divisor`, with a carrier-specific divisor — as distinct from actual weight [search,
store.shopware.com]. Billable weight is `max(actual, volumetric)`, so a light bulky item can cost
more than a dense small one.

## 1.7 Accounts, search, merchandising

| # | Case | Frequency | Verdict |
|---|---|---|---|
| 38 | Guest converting to a registered account, keeping order history | common | bends |
| 39 | **B2B organisation: several logins sharing one account** | common in B2B | breaks |
| 40 | Disjunctive facet counts | universal | fits — already a contract |
| 41 | Out-of-stock items still counted in facets | common | bends |
| 42 | Typo tolerance and synonyms | common | plugin |
| 43 | Manual pinning combined with dynamic sort | common | bends |
| 44 | Curated and computed cross-sell coexisting | common | bends |

**Case 39 adds a third layer to an identity model that already has two.** `docs/auth.md` settles
that one `User` holds credentials while `AdminUser` and `Customer` are separate profiles. B2B needs
an **organisation** that several Customers belong to, owning the address book, order history and
price-list membership — Sylius puts exactly this in its paid B2B tier [search, sylius.com]. Since
Velkoobchod is confirmed live on the shop we must replace (`shop-addons.md`), this is a real
requirement rather than a speculative one, and it lands on a settled decision.

**Case 41 is a scoping decision the availability filter did not have to make.** CLAUDE.md settles
that an availability filter names states, unions them and defaults to none. It does not settle
whether out-of-stock products still *count* toward facet numbers when no availability filter is
active. The Elasticsearch pattern uses `post_filter` precisely so items can be excluded from
results while remaining countable in aggregations, so a facet does not vanish because everything
matching it is temporarily out of stock [search]. Filtering and counting are separate questions;
only the first is decided.

---

# Part 2 — The exotic cases

Chosen for what they stress, not for novelty. Each is a vertical that a conventional
product/variant/price/stock model cannot express without changing shape.

**The single clearest result across every primary source read:** every platform that handles one
of these well did so by introducing a **separate aggregate** — `RecurringOrder`, `FulfillmentOrder`,
`Quote`, a seat with `hold_expires_at` — and **never** by adding fields to Product, Variant or
Order. That is a design rule this core can adopt now, while those aggregates do not yet exist.

## 2.1 The nine structural breaks

Grouping the verticals by *what they break* rather than by industry, because the same break recurs
across unrelated domains and is cheaper to solve once:

| Break | Verticals | Verdict |
|---|---|---|
| Stock is an **interval**, not a count | rental, ticketing, delivery slots | breaks |
| Stock is a **set of identified units**, not a count | licence keys, seats, serialised goods | breaks |
| Price is **not resolvable at browse time** | quotes, auctions, configurators, donations | breaks |
| Ordered quantity ≠ **delivered** quantity | weight-priced goods, grocery substitution | breaks |
| One order **fans out** into independent fulfilments | marketplaces, split shipment, backorder | breaks |
| A line is **system-derived**, not customer-chosen | deposits, WEEE and packaging levies | breaks |
| The "product" is **not a product** | gift cards, memberships, store credit | breaks |
| Availability depends on **who and where the buyer is** | age-restricted, cross-border duty | breaks |
| A reservation must **actively expire** | ticketing holds, rental buffers | breaks |

## 2.2 The cases worth building as tests

Ordered by what they would teach this core, not by how likely we are to need them.

**45 — B2B quote-to-order.** `common` in B2B; **breaks**. The strongest marketplace signal found:
Shopify's app store has a sub-subcategory `pricing-quotes` holding **188 apps** [read,
apps.shopify.com], every one rebuilding the same missing state machine — hide the price, request a
quote, counter-offer, convert. commercetools and Sylius both model `Quote` as a distinct resource
that *converts into* an Order rather than a flag on one [search].

Why it breaks here: a quote is a pricing **fact**, not a pricing **rule**. `PriceResolver` answers
from (variant, currency, group, country, instant) — there is no input for "the number a human
agreed in a conversation last Tuesday, valid for this buyer's next order." Every platform that
does this **copies the agreed number into the order and bypasses the resolver**. Analysed in
`use-case-pressure.md`.

**46 — Bundles, kits and gift sets.** `common`; **breaks**, and this one is already required.
The README names gift sets as a live requirement of the shop, and `shoptet-audit.md` records their
composition as still unaudited. **No core among the eight ships bundles in its base model** —
unanimous [read, `reference/`]. commercetools' proven pattern is instructive: the bundle is a
product whose master variant holds components as attributes; adding it to a cart creates **one
priced line for the bundle** (`inventoryMode: None`) **plus a zero-priced line per component**
purely to track stock [read, docs.commercetools.com]. So the components exist twice, deliberately.

Why it breaks here: a bundle's stock is `min(component availability ÷ required quantity)` — a
computed value over *other* variants' facts, not a fact about this variant. CLAUDE.md's rule that
price and stock live on the variant is violated by construction. Shopware shipped the obvious bug:
bundle price and stock derived from whichever variant happened to be first in an unsorted
collection [search].

**47 — Subscriptions.** `common`; **breaks**. Also unanimous: absent from every core's base model
[read, `reference/`]; every hit was an event-bus subscriber or a GraphQL subscription type.
commercetools' GA design is the one to study — `RecurringOrder` is a **separate resource** linked
by `originOrder`, with `priceSelectionMode` as an explicit enum of `Fixed` (locked at creation) or
`Dynamic` (re-evaluated each recurrence) [search, docs.commercetools.com].

That enum is the interesting part. "Price at what time" is a genuine ambiguity, and commercetools
made it stored data rather than an implementation accident. `PriceContext.at` already carries an
instant for exactly one evaluation; a subscription needs N evaluations at N future instants that
do not exist yet, plus a stored policy for which instant governs each.

**48 — Rental.** `niche` for this shop; **breaks**. Included because it is the cleanest test of
the availability seam. Availability is a calendar, not a count: the same SKU can be free Jan 1–5
and booked Jan 3–8 simultaneously. Odoo models turnaround explicitly as a *Security Time* in hours
that blocks a unit between two rentals [search, odoo.com]. `AvailabilityResolver` returns one of
four states for a variant with no time argument at all — it is structurally incapable of answering
"is this free 10–14 July", and no choice among four enum cases fixes that.

**49 — Ticketing and seats.** `exotic` here; **breaks**. Worth building as a test because it
isolates the *expiring reservation*. Ticketmaster models a seat as `(id, event, section, row,
number, status, hold_expires_at)` with status in `AVAILABLE/HELD/SOLD` [search]. A hold is neither
a sale nor a stock adjustment — it is a time-boxed lock that must release itself. An append-only
ledger records what happened; it does not, by itself, expire anything.

**50 — Weight-priced goods.** `niche`; **breaks**. The purest test of two-phase pricing: you order
~500 g, the picker cuts 512 g, you are charged for 512 g. Ordered quantity is not authoritative
for invoicing, and the final amount **cannot be captured at order time because it is not yet
known**. Sylius has an open, unresolved issue for decimal quantities alone, noting it would touch
quantity storage, adjustments and shipping calculators [search, Sylius#2551].

**51 — Digital goods and licence keys.** `niche`; **breaks**. Included because it corrects a
tempting simplification. "Digital means no stock" is wrong: a finite key pool **is** stock, made of
identity-bearing tokens that must never be issued twice and cannot be returned to the shelf after
a customer has seen one. Medusa separates `requires_shipping` from `manage_inventory` precisely so
a digital product can still track finite quantity [read, docs.medusajs.com]. This is the
serialised-goods problem (#53) wearing a digital costume.

**52 — Marketplaces and split fulfilment.** `exotic` here; **breaks**. Shopify's answer is the one
to study: `FulfillmentOrder` is its own resource, and requesting partial fulfilment **splits it
into two**, recursively [search, shopify.dev]. That Shopify needed a separate object rather than
fields on Order is itself the evidence. Retrofitting is documented as brutal — Magento has no
seller concept anywhere in its schema [search, vendor source, treat as self-interested].

**53 — Serialised and refurbished goods.** `exotic`; **breaks**. Every unit needs individual
identity, and condition grade is a property of the *unit*, not the SKU — two units of one variant
legitimately carry different prices. This needs a third tier below Product/Variant, which most
models never anticipate because "variant" is designed to be the most specific thing worth
distinguishing. This vertical proves that assumption false.

**54 — Gift cards and store credit.** `common`; **breaks**, and it is not a product. Three
answers among the cores, and **none treats it as a payment-method subclass or an ordinary
product** [read, `reference/`]: a balance ledger in core (Saleor, with a DB check constraint
enforcing non-negative balance; Spree, with its own state machine), a core flag plus a first-party
plugin holding the ledger (Medusa), or absent entirely (Sylius, Vendure, Shopware, WooCommerce).
Shopify treats it as a **payment method** in its order data, and issues store-credit refunds
through the same mechanism [search].

The accounting is the reason it cannot be a product: a gift-card sale is a **liability**, not
revenue; revenue is recognised on redemption against a real product. Model it as a product and
revenue is recognised twice, at the wrong times — which breaks reporting silently rather than
visibly.

**55 — Deposits, returnables and levies.** `common` in the EU; **breaks**. A German Pfand line, a
WEEE levy, a packaging levy: a priced line the customer never chose, derived from another line's
product type, with its own tax treatment and its own possible later refund. A line-item model
where every line traces to something the customer selected has nowhere to put it. The 2024 EU
Packaging and Packaging Waste Regulation pushes every member state toward mandatory deposit-return
schemes [search], so this stops being a German edge case.

**56 — Age-restricted and regulated goods.** `niche`; **breaks**. Shippability is a function of
(product, destination), and eligibility a function of (product, verified buyer). Both make
availability depend on *who is asking and where they are* — which `AvailabilityResolver` cannot
express, since it takes only a variant.

**57 — Auctions and pay-what-you-want.** `exotic`; **breaks**. Included as the limit case: price
is not a function at all, but the maximum of a mutable growing set, or a number the customer types.
It inverts the direction of price determination, and no resolver-shaped seam can host it.

## 2.3 Verticals deliberately given no weight

Recorded so the omission is a decision rather than an oversight: crowdfunding pre-sales,
appointments with staff as a second scarce resource, memberships as a permission rather than a
good, and franchise multi-store with a shared catalogue. Each was found to live in a separate
purpose-built platform rather than inside any surveyed commerce core [search], which is itself
the finding: these were judged not to fit the commerce aggregate model at all.

---

# Part 3 — What the marketplaces say merchants extend

The category taxonomies of plugin marketplaces are the best public proxy for what merchants need
and do not get. Full evidence and the blocked sources are in the research notes; the load-bearing
results:

**A category exists because the core could not do it.** Three cases are well-evidenced:

1. **Quote-to-order** — 188 apps in one Shopify sub-subcategory [read], all rebuilding one missing
   state machine. Discussed above as case 45.
2. **Subscriptions** — Shopify shipped Selling Plans only in 2021, years after subscription
   commerce was common; its own free native app is described as product-focused rather than
   relationship-focused, and paid apps still dominate [search]. Magento returns **554** extension
   results for "subscription" [read, commercemarketplace.adobe.com].
3. **Product configuration** — five independently branded Magento vendors sell overlapping "custom
   options" extensions solving the identical problem [search]; Sylius gates its Product
   Configurator behind paid Sylius Plus [read, addons.sylius.com].

**The quieter signal is which modules Sylius charges for.** Product Configurator, Multi-source
Inventory and Returns Management are all Sylius Plus rather than free community plugins [read].
For a core designing its seams now, that is a list of the three domains a comparable PHP core
judged too valuable to give away — which is where getting the *interface* right has the most
leverage, whoever eventually implements it.

**Sourcing gaps, stated rather than filled.** PrestaShop Addons returned HTTP 403 on every URL —
no PrestaShop claim here is verified. WooCommerce.com's own taxonomy is JavaScript-rendered and
could not be read; WordPress.org was substituted, which skews to free plugins and omits paid
official extensions such as Bookings and Memberships entirely. Packagist's type filter is
client-rendered and returned nothing. Weight-priced goods, prescription goods and auctions appear
in **no** marketplace taxonomy searched — either genuinely unserved, or named something this
search did not find.

---

# Part 4 — Regulatory cases

Regulation is a use case: something the shop must be able to do, and several demand data the model
would not otherwise keep. Every statute quoted here was **read** — EUR-Lex would not render under
fetching, so verbatim text comes from `gesetze-im-internet.de` and `zakonyprolidi.cz`, which did.

**The finding that reframes this whole part:** almost nothing in the EU Cosmetics Regulation is an
online-display obligation, and almost everything that *does* bind this shop is either a **market
dimension** or a **retained-history requirement**. Two rules even invert between countries, so a
boolean cannot hold them.

## 4.1 The Omnibus 30-day reference price

**58 — Lowest price in the previous 30 days.** `universal` in the EU; **breaks**.

Directive (EU) 2019/2161 inserted Article 6a into 98/6/EC, EU-wide from 28 May 2022. Czech
implementation is **§12a of zákon č. 634/1992 Sb.**, inserted by zákon č. 374/2022 Sb., in force
**6 January 2023** [read, coi.gov.cz]. Germany is **§11 PAngV** [read, gesetze-im-internet.de],
with the DE-specific twist that the lowest price is determined **per distribution channel** —
online separately from each branch. Poland implements the same floor from 1 January 2023 [read,
uokik.gov.pl].

**Why it breaks:** `ResolvedPrice::$originalGross` carries "what this price replaced", which is the
*previous* price. The Omnibus reference is a **minimum over a trailing 30-day window**, computed
per market. Nothing in the model retains price history at all, and a computed minimum cannot be
derived from a single previous value.

Three sub-rules that make it harder than "keep a price log":

- **A percentage must be derived from the reference price.** CJEU C-330/23 (Aldi Süd, 26 September
  2024): advertising "−30%" next to a compliant "was" price is not enough if the percentage was
  chosen independently [read via legal summary — case not verified against the judgment text].
  So the badge and the struck-through price must come from one computed value.
- **A discount sequence resets on any gap or increase.** An uninterrupted run of deepening
  markdowns stays anchored to the price before the *first* one; interrupt it and a fresh 30-day
  baseline starts [read, ČOI]. Reconstructing that from raw history is fragile — an explicit
  "discount episode" is simpler and auditable.
- **Markets must not leak.** CZ, PL and DE are independent legal regimes; a reference price
  computed across them is wrong in all three.

**Unverified and directly material:** whether cosmetics qualify for the perishable-goods
exemption. No source addressed it. A PAO marking on a jar is *not* evidence that its price
discounts are exempt — these are unrelated concepts, and assuming otherwise is the tempting error.

## 4.2 Unit pricing, and a change nobody would expect

**59 — Price per 100 ml.** `universal` for cosmetics; **breaks**.

Germany is precise and was read directly: **§4 PAngV** requires it, **§5** fixes the reference
units at 1 kg / 1 l, with **100 g / 100 ml** for small customary quantities, and exempts goods
under **10 g or 10 ml** [read, gesetze-im-internet.de]. The 2022 reform removed the old
"≤250 g may quote per 100 g" shortcut.

**The Czech side moved recently and is easy to miss:** vyhláška č. 291/2024 Sb., effective
**1 January 2025**, reintroduced mandatory unit pricing for a named list of packaged **non-food**
products [read, mpo.gov.cz]. **Whether cosmetics appear in its annex is unverified** — one pass
asserted it, another could not corroborate it. That is a priority follow-up, because it decides
whether this applies to the whole catalogue today.

**Also unverified, and awkward:** a possible cosmetics/fragrance carve-out in §4(3) PAngV was seen
on one fetch and could not be reproduced on a second.

**What it demands:** net content as a **first-class numeric attribute with a unit** on every priced
variant — not a string in the description. Unit price is then computed at read time. The
reference-unit policy must be **table-driven per market and package-size bracket**, since both
Germany (2022) and Czechia (2025) changed theirs by legislation. Exemptions need a *reason*, not a
boolean: small-pack, product-type, and jurisdictional exclusions are different logics.

## 4.3 VAT across three markets

**60 — OSS and the €10,000 threshold.** `universal` once PL/DE open; **breaks**. The single
largest data-model implication in the regulatory set.

Since 1 July 2021 there is **one combined EU-wide annual threshold of €10,000 net**, pooling *all*
cross-border B2C distance sales of goods **plus** telecom/broadcasting/electronic services — the
Commission's own wording is that "the sum of all of these supplies must not exceed EUR 10,000"
[read, vat-one-stop-shop.ec.europa.eu]. It is **not per destination country**, and it is tested
against the current *and* preceding calendar year. Below it, Czech VAT; above it, the destination
country's rate from the first sale that crosses.

**What it demands, and the part that is easy to get wrong:** VAT treatment is a function of
`(destination, product tax category, date, and whether the threshold had been crossed at that
moment)`. That last term is **stateful and time-dependent**, so the resolved rate must be
**snapshotted onto the order at creation** and never recomputed. A historical order's VAT must not
silently change because a threshold was crossed months later.

**61 — Intra-Community supply and VIES.** `common` in B2B; **breaks**.

A terminology correction worth keeping: for a goods seller this is an **intra-Community supply
exempt under Art. 138**, not "reverse charge" (Arts. 194/196), which is the services mechanism.
Since the 2020 quick fixes (Directive (EU) 2018/1910), a **valid VAT number is a substantive
condition** of zero-rating, not a formality.

So validation cannot be a boolean. It is a record — `{vatNumber, validatedAt, result,
consultationReference}` — belonging to **the order**, not merely cached on the customer, because
the authority's question is whether you validated it before zero-rating *that* transaction. A
distinct state for "VIES unreachable" versus "invalid" matters too: they warrant different
policies, and a blocking checkout dependency on a flaky external service is a real availability
risk. This is the second instance of §1.2's disclose-then-prove pattern.

**62 — EET is abolished, and is being reintroduced.** `universal` in CZ; **fits today**.

EET ended **1 January 2023**; the official portal now serves an expired certificate, which is its
own evidence. But "EET 2.0" is live legislation: government approved 4 May 2026, Chamber passed it
15 July 2026, **Senate returned it with amendments 19 August 2026 — not yet enacted as of
31 August 2026**. The draft phases it in from 1 January 2027, and the second wave (1 July 2027)
**explicitly names "e-commerce with pickup points"**.

Scope is limited to **contact payments** — cash, card or QR presented in person at collection.
A purely online-paid shop is likely outside it; a shop offering cash or card **at a pickup point**
is named in the draft. Given §1.6's finding that pickup points are how most Czech parcels move,
this is a live risk rather than settled history.

**What it demands now:** nothing to integrate — which is worth stating, because it keeps a
synchronous, fail-loud external call out of checkout. What it does justify is modelling **payment
channel as in-person versus remote**, since that is precisely the axis EET 2.0 discriminates on,
and it costs almost nothing today. The abolish-then-revive history is also the argument for
compliance flags carrying **effective-date ranges rather than being booleans**.

**Unresearched, and it blocks money code:** CZ VAT rounding, including the 2025 cash-rounding rule.
Flagged in §1.5 from the Shopify side; the Czech rule itself was not reached.

## 4.4 Cosmetics: the storefront obligations that mostly are not

**63 — What a cosmetics product page must show.** `universal` here; **fits** — and this corrects a
natural assumption.

Regulation (EC) No 1223/2009 was read directly [read, health.ec.europa.eu consolidated PDF].
Article 19(1) requires responsible person and country of origin, nominal content, durability or a
PAO symbol, precautions, batch number and the full INCI list — **on the container and packaging**.
**The word "website" appears nowhere in Article 19.** CPNP notification (Art. 13) is a
responsible-person-to-Commission duty with no consumer-facing component at all.

The actual hook for publishing INCI online is **Directive 2011/83/EU Arts. 5–6** — disclose the
"main characteristics" before a distance contract. That is an open-textured standard, not an
enumerated duty, and no ruling was found tying it to INCI publication. So showing ingredients is
defensible practice plus overwhelming commercial expectation, not a cited mandate. Worth knowing
before treating it as a compliance blocker.

**64 — The intake check, which is the real retailer duty.** `universal`; **breaks**.

**Article 6(2)** binds distributors — and Recital 14 confirms that includes online retailers: before
making a product available, verify the labelling is present, the language requirements are met, and
**the date of minimum durability has not passed**. That is a **stock-intake gate**, not a catalogue
validation. **Article 7** requires identifying a batch's supplier and recipients **for three years**.
**Article 23** puts an independent, non-delegable duty on distributors to report serious undesirable
effects — forwarding a complaint to the manufacturer does not discharge it.

**What it demands:** batch/lot tracking at the **stock-unit level, not the catalogue level** — two
lots of one SKU carry different batch codes and expiry dates. A `Batch` entity with
`{batchNumber, variant, supplierReference, receivedAt, durability|paoMonths, labelVerifiedAt}`,
with `receivedAt` starting the three-year clock, and ideally fulfilment recording which batch
shipped. That last part is cheap now and load-bearing the moment Article 7 is exercised.

It also lands on §2.2's stock findings: batches make availability a set of identified lots rather
than a count — the serialised-goods break (#53) in a mild, mandatory form.

**GPSR (Regulation (EU) 2023/988)**, applicable since 13 December 2024, was reported to add a duty
to contact affected consumers directly where their details are held [unverified — EUR-Lex returned
empty]. If confirmed, that is a much stronger driver for batch-to-customer linkage than anything in
1223/2009. Worth resolving.

**65 — The professional-only catalogue.** `common` here; **bends** — and it is two things, not one.

**No general statutory basis was found** for gating a B2B catalogue behind a verified trade licence.
Kosmetické služby is a regulated trade governing who may *perform treatments*; it says nothing about
who may *buy*. So the Velkoobchod-style restriction is **commercial policy**.

But a narrow genuine exception exists: **Annex III of 1223/2009** restricts specific formulations to
professional use — hydrogen peroxide capped at 12% generally, with higher-concentration
hair/lash/brow tinting products professional-only — and Art. 19(1)(d) requires professional-use
warning text. Some formulations genuinely cannot be sold to the public at all.

**These must not collapse into one flag**, because they fail differently: one is a hard compliance
gate that applies EU-wide regardless of this shop's commercial model; the other is a pricing and
visibility tier. Whether any of the shop's SKUs is Annex-III restricted is a per-product legal question
for the client, not a researchable generality.

## 4.5 Levies: background costs, except when they must be shown

**66 — Packaging levies.** `universal`; **fits** — nothing customer-facing.

EKO-KOM (CZ, zákon č. 477/2001 Sb.), Verpackungsgesetz/LUCID (DE) and BDO (PL) are all **seller-paid
background costs, never an invoice line** [read, ekokom.cz, verpackungsregister.org]. The reason is
structural: fees are computed from **aggregate periodic packaging weight per national market**, not
per transaction, so a per-order line is mechanically impossible. LUCID explicitly captures foreign
sellers shipping into Germany — no subsidiary needed.

What the model needs is only reporting data: packaging material and weight per SKU, aggregable per
destination country and period — the same "resolved per destination" dimension OSS already needs.

**67 — The eco-levy that inverts between countries.** `niche` today; **breaks** if devices are ever
sold.

Not applicable to plain cosmetics, but plausible for a K-beauty shop adding LED masks or cleansing
brushes — and it is the sharpest illustration in this document of why a boolean will not do:

| | Device eco-levy | Battery levy |
|---|---|---|
| **Czechia** (zákon č. 542/2020 Sb.) | **Must** be a visible separate invoice line, binding every seller down to the retailer [read, ecobat.cz] | Showing it is **forbidden** — must be in the price |
| **Germany** (§7 ElektroG) | **Forbidden** to show to a consumer — *"darf die Kosten … gegenüber dem Endkunden nicht ausweisen"*; B2B may [read, gesetze-im-internet.de] | not researched |

The same fee must be shown in one country and hidden in the next, and within Czechia the rule flips
between the device and its battery. So this is a **per-market, per-levy visibility policy**
(`visible` / `bundledIntoPrice` / `notApplicable`) resolved at invoice time — and a distinct named
price component, never merged into VAT.

The actionable requirement today is modest: the invoice breakdown must be **extensible to more than
one named levy line beyond VAT**.

## 4.6 Consumer rights, where the sharpest correction is

**68 — The 14-day withdrawal, and the hygiene exception that is not a category rule.**
`universal` in the EU; **breaks**.

Both texts were read directly. **Article 16(e)** of 2011/83/EU exempts *"the supply of **sealed
goods** which are not suitable for return due to health protection or hygiene reasons and **were
unsealed after delivery**"*; **§1837(g) NOZ** mirrors it [read, EUR-Lex; zakonyprolidi.cz].

**This is a conjunctive two-part test, and it is commonly mis-stated in retail as "cosmetics are
exempt".** Neither text names cosmetics — or any category. The good must be genuinely unsuitable
for hygienic resale once opened (a per-SKU judgement the seller must justify), **and the seal must
actually have been broken**. An unopened, still-sealed cosmetic is **always returnable** within the
window. For this catalogue specifically, that is the difference between a defensible policy and a
consumer-protection complaint.

Two refund details that need data the model would not otherwise keep:

- Delivery cost must be refunded **only up to the cheapest standard method the trader offers**
  (Art. 13(2); §1832(2)) — so the refund needs the price of a shipping method the customer *did not
  choose*, **as it stood at order time**, which must therefore be snapshotted.
- The trader may withhold the refund until goods are returned **or** proof of dispatch is shown —
  **whichever comes first**, not both.

Failure to inform the consumer of the right extends the window from 14 days to **one year**
(§1829(4)). That is the third instance of disclose-then-prove.

Withdrawal must be evaluated **per line**: a mixed cart can hold one sealed returnable item and one
opened exempt one. And `sealBroken` is asserted at return-request time, combined with a per-product
flag — never inferred from "is this a cosmetic".

**69 — Reklamace after the 2023 reform, and a resolved conflict.** `universal` in CZ; **breaks**.

Zákon č. 374/2022 Sb., in force **6 January 2023**, transposed Directive (EU) 2019/771, shifting the
framing from *záruka* to **"jakost při převzetí"** (§2161) and **"práva z vadného plnění"** (§2165).

**The burden-of-proof period was reported inconsistently across sources — six months in one, flagged
as conflicting in another — and the statute settles it at one year.** §2161(5) NOZ, verbatim:
*"Projeví-li se vada v průběhu **jednoho roku** od převzetí, má se za to, že věc byla vadná již při
převzetí…"* The directive permits one or two; Czechia chose **one**. The same clause tolls the
period while the buyer cannot use the item, so it is **not plain date arithmetic** — the clock
pauses during repair.

The overall liability window is **two years** (§2165(1)). The **30-day** complaint deadline is
unchanged and lives in the Consumer Protection Act, not the civil code — §19(3) of 634/1992 Sb.
requires resolution **and notification** within 30 days, extendable only by mutual agreement; §19(4)
makes missing it an **independent** right to withdraw or demand a discount, regardless of the
underlying claim's merit.

**70 — B2B is a different regime, not weaker protections.** `common`; **breaks**.

§2158(1) NOZ opens *"**Je-li kupujícím spotřebitel**…"* — where the buyer is a consumer. The entire
modern conformity regime is consumer-scoped, and §1829 scopes withdrawal the same way. **A business
buyer has no statutory withdrawal right and none of these defect protections**; B2B falls back to
freely negotiable contract terms.

So `buyerType` is not a parameter that changes constants — it selects **which body of law applies**,
gating both #68 and #69 together. With Velkoobchod live, this is current, and it lands on
`docs/auth.md`'s settled separation of credentials from profiles: the consumer/business distinction
has to be a first-class, canonical fact rather than an inference from whether a VAT number happens
to be filled in.

**Not researched, and needed before PL/DE:** whether Poland and Germany chose one year or two for
the presumption. Assuming Czechia's one year holds elsewhere would be wrong if either took the
two-year option.

## 4.7 Feeds and pickup points

**71 — Heureka has no stock boolean.** `universal` in CZ; **bends**. The
required field is `DELIVERY_DATE`, a day count with 0 meaning ships immediately, and there is no
boolean availability field in the spec [read, heureka.github.io]. Mandatory fields are `ITEM_ID`
(≤36 chars, stable), `PRODUCTNAME` (≤200), `PRICE_VAT` and `URL`.

Two consequences: the export needs a **stable public identifier** that survives internal refactors,
and a **mapping table per engine** — Heureka's CPC taxonomy, Zboží.cz, Ceneo.pl and idealo do not
share codes with each other or with our taxonomy.

**"Ověřeno zákazníky" is a fire-and-forget notification**, which fits `docs/pipeline-hooks.md`'s P2
events exactly — a failure to reach Heureka must never fail an order. Its consent must be **its own
named, revocable flag**, not reused from general marketing opt-in, since the API call's basis is
that specific consent.

**72 — A pickup point is not an address.** `universal` in CZ; **breaks**. Packeta's widget returns
an **opaque carrier-specific point ID** plus address metadata [read, widget.packeta.com/v6]. Both
halves are needed for different consumers: the carrier's label API wants the ID, a human wants the
address.

**The address must be snapshotted, not referenced** — a carrier can relocate or close a point after
the order, silently corrupting historical orders and invoices. An order carries **either** a
shipping address **or** a delivery point, so `ShippingMethod` needs a type discriminator rather than
forcing pickup points into the address model. Poland's market standard is InPost and Orlen Paczka
rather than Zásilkovna, so this must be an interface per carrier from the start.

## 4.8 What the regulatory sweep could not verify

Recorded because the gaps are load-bearing, not decorative. Full list in the research notes; the
five that would change a design decision:

1. **§29 of zákon č. 235/2004 Sb.** — the Czech invoice mandatory-field list. Not fetched in any
   attempt (zakonyprolidi.cz returned 403). It directly drives the `Invoice` entity, so it must be
   confirmed before that is built.
2. **CZ VAT rounding**, including the 2025 cash-rounding rule — effectively unresearched, and money
   code depends on it.
3. **Whether vyhláška č. 291/2024 Sb. names cosmetics** — decides whether Czech unit pricing applies
   to this catalogue today.
4. **The §4(3) PAngV cosmetics carve-out** — seen once, not reproducible.
5. **PL/DE defect-presumption periods** — one year or two, needed before expansion.

Two targets are **actively moving** and need re-checking before implementation rather than before
launch: **EET 2.0** (mid-legislature, naming e-commerce with pickup points) and **German BNPL
regulation** (reportedly in force around 20 November 2026).

# Part 5 — What to build first as a test

If the point is to find imperfections rather than to admire a list, these six find the most per
unit of effort — each isolates one structural break, and all but the last land on seams that exist
today.

| Order | Test | Isolates | Why first |
|---|---|---|---|
| 1 | **Cart discount apportioned to lines, then one line returned** | apportionment | Highest leverage; silently wrong in tax and refunds; no cart exists yet, so it is free to get right |
| 2 | **A quote's agreed price becoming an order** | provisional price | 188 apps say the seam is missing; decides whether `PriceResolver` is the only price authority |
| 3 | **A gift set whose components sell independently** | derived stock | Already required by the README; violates "price and stock on the variant" by construction |
| 4 | **A rental asked for a date range** | interval availability | Proves whether `AvailabilityResolver` can ever answer a time question |
| 5 | **An order half-shipped, then charged back** | independent axes | Tests the state model before it is written, against three cores that removed theirs |
| 6 | **A gift card bought, then spent** | not-a-product | Cleanest test that the catalogue is not the only place a sellable thing can live |

Each is written as a failing test first, per the project's own rule that a bug is revealed before
it is fixed. A test that passes immediately has found nothing — and for tests 1 through 4, passing
immediately would itself be the surprising result.
