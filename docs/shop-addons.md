# What the shop actually runs

Reported by the shop owner 2026-08-04. This is the first document in the audit series that records
**confirmed usage** rather than platform capability — it is the missing half of
`shoptet-platform-features.md`, and it settles several questions the storefront could not.

**The services are named by kind, not by vendor.** A kind is all the design needs, and the
combination of vendors would identify the shop.

**Two kinds of statement appear below and must not be confused:**

- **What the shop runs** — the list in the next paragraph. Source: **the shop owner, verbally.**
  Not verified against the admin. It is the strongest evidence in the whole audit series about
  *usage*, and the only evidence of its kind we have.
- **What each kind of service needs from the core** — from search-result summaries of the
  services' own pages, from Shoptet's documentation (`[A1]` below, and for customer groups the
  pages `shoptet-platform-features.md` cites), consulted 2026-08-04, and our inference, marked as
  such.

The shop runs eight add-ons and services:

- Shoptet's wholesale add-on, **Velkoobchod**;
- a Czech **e-mail marketing service** with an API;
- an older **e-mail marketing add-on**;
- **Shoptet's own campaign tool**;
- a **personalisation and product-recommendation service**;
- a **verified-review service**;
- a **card payment gateway**;
- a **countdown timer** on discounted prices.

The shop owner's own caveat is important and is carried forward everywhere below: *"not sure what
are really vital for them."* **Installed is not the same as vital.** Deciding which of these are
have-to is a conversation with the shop owner, not something derivable from this list. What the
list does establish is the *outer bound* of what a shop of this kind expects a core to cover.

## Settled: Velkoobchod is active

The open question from both prior documents — is the paid **Velkoobchod** add-on active? — is
answered: **yes**.

That closes it definitively. The shop has real Shoptet customer groups with their own price
list, and Velkoobchod is precisely the add-on that unlocks multiple price lists, the
wholesale-group flag and `Vyžaduje autorizaci` manual approval of registrations.

So **B2B group pricing is have-to**, exactly as the ajajaj README assumed. The earlier
storefront-derived reading ("marketing, not a system") is withdrawn in full; open prices to
anonymous visitors simply meant group pricing applies after login.

Consequences:

- The commercetools scoped-price model (currency × country × **customer group** × channel ×
  validity) regains its original justification — the customer-group dimension is needed on day one.
- Still to confirm in the admin: how many price lists exist, whether registration approval is
  actually switched on, and whether per-group **product visibility** is used (Shoptet's docs
  document per-group *pricing* but are silent on per-group *visibility*, while the README assumes
  both).

## E-mail is a subsystem, not a feature

The shop owner's own observation, and it is correct — this is the largest under-scoped area found
so far. Look at what the list actually is: **four of the eight are e-mail or e-mail-adjacent**
(the e-mail marketing service, the older e-mail add-on, Shoptet's campaign tool and the
recommendation service), plus the review service, which collects reviews *by e-mailing customers
after purchase*.

A hosted platform absorbs all of this invisibly; a core has to provide for it deliberately.

### Two distinct kinds of e-mail, which must not be conflated

**1. Transactional** — order confirmation, status change, registration, password reset, invoice
delivery. Shoptet ships these as editable templates with dynamic tags (`#ORDER_CODE#`,
`#ORDER_DATE#`, `#WEBSITE_NAME#`), reusable template parts, and **triggering on order-status
change** `[A1]` [read]. These are not optional and not marketing: a shop that cannot send an order
confirmation is not a shop. **This is firmly have-to and it is core responsibility**,
even if delivery is outsourced.

Note the source page enumerates the *mechanism* (template types, tags, status triggers) but **does
not list every system e-mail Shoptet sends**, and is silent on multi-language templates. The full
inventory of e-mails a shop needs is still an admin question.

**2. Marketing / lifecycle** — campaigns, newsletters, segmentation, abandoned cart, product
recommendations, post-purchase review requests. This is what the e-mail marketing, recommendation
and campaign services do. **This should not be rebuilt.** It is a mature third-party market and
rebuilding segmentation and campaign tooling would be a project on the scale of the shop itself.

The user's stated direction — **solve these via third-party services through their APIs** — is
right, and it aligns with the README's API-first rule rather than straining it. The core's job is
to *emit the events and expose the data* these services consume, not to own the sending.

### What the core must therefore provide

- **A transactional mail capability of its own**, template-driven, triggerable on order-status
  change, multi-language from the start (PL/DE are a design constraint today, and e-mail templates
  are exactly the kind of thing that is painful to localise retroactively).
- **An event stream** covering the lifecycle these tools consume: order placed, order status
  changed, cart abandoned, product viewed, customer registered, order delivered.
- **A data feed / API** exposing products, customers and orders. Both the e-mail marketing service
  and the recommendation service pull precisely this — the first takes contacts plus purchase
  behaviour (abandoned cart, orders, last viewed product); the second ingests Shoptet data feeds
  and does its own customer tracking.
- **Outbound webhooks**, since that is how these integrations are fed in practice.

This is a genuine architecture requirement and it lands early: the event model and the feed
endpoints are not things to bolt on after the catalogue is built.

### Per-service notes

| Service | What it does | Note for the core |
|---|---|---|
| **E-mail marketing service** | Czech e-mail marketing + **transactional** sending via API | Its open API takes contacts and purchase behaviour (abandoned cart, orders, last viewed product), and it can send a transactional template — so it could cover *both* kinds of mail. Strongest candidate for the outsourced-delivery route *(our judgement)*. |
| **Recommendation service** | AI personalisation, product recommendation, automated campaigns | Consumes Shoptet data feeds and does its own on-site customer tracking. Needs feeds + a tracking hook, not just webhooks. |
| **Shoptet's campaign tool** | Shoptet's own campaign tool | **Platform-bound — exists only on Shoptet.** That inference follows from it being a Shoptet-native add-on; its actual feature set was **not researched**. |
| **Older e-mail add-on** | Older e-mail marketing add-on | **Deprecated**, by a competitor's account that Shoptet steers users to a replacement (a party with an interest, seen through a search summary). Likely legacy at the shop — worth confirming rather than supporting something already dead *(our inference; the shop owner did not say it is unused)*. |
| **Verified-review service** | Verified-review collection, feeds Google/Microsoft rich-result stars | Reviews are stated to be **the shop's property**, so they should be exportable. Answers the earlier open question: reviews are neither native Shoptet nor Heureka — a shop moving onto the core re-points this integration and keeps its collected reviews. |

**The review service also resolves the review question** left open in `shoptet-audit.md`. It is a
third party with its own API, its reviews carry Google rich-result stars (an SEO asset that must not
break when a shop changes platform), and ownership of the review data is stated to be the shop's.

## The other add-ons

- **The card payment gateway**. Have-to, and a hard one: payment integration must work on day
  one, and card-on-file/recurring arrangements do not always move cleanly. Whether a shop keeps
  its gateway or moves to another (Comgate, GoPay, Stripe) is a decision worth raising early,
  because it affects the checkout design.
- **The countdown timer** on discounted prices. Small, but it confirms that promotions carry
  **validity windows with a visible deadline**. That is another vote for the commercetools price
  model's validity-period dimension, and it means the API must expose the promotion's end time,
  not just the discounted price.

## What this changes about scope

Newly confirmed as **have-to**:

1. **B2B customer groups with a group price list** — Velkoobchod is live.
2. **Transactional e-mail**, template-driven and status-triggered.
3. **Payment gateway integration** (the current gateway or a deliberate replacement).
4. **Review integration** — preserving the collected reviews and their Google rich-result stars.
5. **Promotion validity windows exposed via API**, including end time.

Newly confirmed as **should-have**, to be integrated rather than built:

6. Marketing/lifecycle e-mail and personalisation, via the APIs of services built for it —
   requiring the core to expose events, feeds and webhooks.

Still open, still needing the admin or the shop owner:

- Which add-ons are **vital** versus merely installed — the shop owner's own caveat.
- Whether the **older e-mail add-on** is actually in use or legacy (it is deprecated
  platform-side).
- Number of price lists, whether registration approval is on, whether per-group product visibility
  is used.
- Which **payment gateway** a shop of this kind needs the core to support first.
- What **Shoptet's campaign tool** actually does for them — not researched at all, and it is the
  one add-on that exists only on Shoptet.

## Sources

The list itself is **reported by the shop owner (2026-08-04), not verified against the admin.**
What each kind of service does comes from **search-result summaries** of its vendor's pages, not
from pages that were read, consulted 2026-08-04; the vendors are not named here, so neither are
those pages. Treat those descriptions as directional. `[read]` = page fetched and read.

| # | Source | Used for |
|---|---|---|
| `[A1]` | [Shoptet — Šablony e-mailů](https://podpora.shoptet.cz/sablony-e-mailu/) [read] | System vs order-status e-mails; template parts; dynamic tags; status-change triggering; **does not enumerate all system e-mails, silent on multi-language** |

**Unsourced entirely:** Shoptet's campaign tool, the payment gateway and the countdown timer were
not researched. What is said about them above is inference from what they are and from the shop
owner's list, and should be treated accordingly.
