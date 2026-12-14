# What people say about e-shop cores

`core-survey.md` read documentation and `core-code-study.md` read source. Both answer *how these
systems are built*. Neither answers **what it is like to live with them** — which is a different
question, and the one that decides whether a core is still pleasant in year three.

Three audiences, deliberately kept apart because they want incompatible things:

- **Developers** — who extend and upgrade the thing.
- **Merchants** — who run a shop on it every day.
- **Shoppers** — who never know which core they are using, and whose behaviour is measurable.

## The shopper axis needs reframing to stay honest

Shoppers cannot name the core behind a shop, and usability research tests **sites, not platforms**.
So "what do shoppers think of Vendure" has no answer, and asking for one produces confident
invention.

The answerable version: **does each core's default storefront support the behaviours research says
shoppers need, or must every shop build them itself?** A capability the core ships is one every shop
on it gets. One the core omits is one most shops will get wrong — the measured failure rates (14–15%
of sites forbidding multi-select facets, 34% breaking the back button, 62% hiding guest checkout)
are largely a record of what cores left to their users.

That version is checkable against the source we already have cloned, rather than against opinion.

## Why this is worth doing separately

The code study tells us what a design *is*. It cannot tell us that a design is widely regretted, that
upgrades strand people on old versions, or that an admin screen is loathed by the person using it
forty times a day. Those only show up in complaints.

The merchant question is the one most directly load-bearing for us. `shoptet-audit.md` establishes
what the shop *uses*; it does not establish what the shop finds painful, or what would make a move
onto a new core feel like an upgrade rather than a lateral move. **"Why merchants leave a platform"
names the features whose absence is fatal** — which is exactly the have-to tier, arrived at from the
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

---

# Developers

**Method limitation, stated first:** Reddit was inaccessible to the research, so r/PHP, r/magento and
r/woocommerce are absent. Evidence is GitHub issues, Hacker News, vendor upgrade docs and
practitioner blogs. Two premises in the brief were **corrected by the evidence** — noted below.

## The single strongest signal: everyone is retreating from open extensibility

Three cores, independently, are walking back hook-based extension after living with it:

- **WooCommerce**, explicitly: *"we will favor explicit APIs and interfaces for integrations over
  action and filter hooks."* Its React Cart/Checkout blocks fire **no classic PHP hooks at all** —
  ~35 of 2,500+ migrated — and its own FAQ concedes plugins "won't be visible" and may "break the
  experience".
- **Solidus** (the Spree fork) states its technical goal as **"no more `class_eval`"** — a direct
  repudiation of monkey-patch extension. Reported outcome: stores "finally able to upgrade without
  countless roadblocks".
- **Saleor**, structurally: the whole Plugins API is deprecated in favour of Apps.

This convergence matters more than any single core's opinion. **The explicit-interface seam cannot be
retrofitted after 2,500 hooks exist** — which is an argument for building
[data-sources.md](data-sources.md)'s narrow interfaces and the typed pipeline now rather than
"opening things up" first and constraining later.

Our direction is aligned. Worth noting the one place it might not be: "internal plugins only, full
access to everything" (`core-survey.md`) is the permissive stance these cores are retreating *from*.
Trusted-authorship makes the security argument go away; it does **not** make the evolvability
argument go away, and evolvability is what actually bit them.

## Upgrades are where cores die

**Upgrade burden is the dominant complaint across every core with enough evidence to judge**, and it
concentrates in one place:

> Upgrade pain lives in the **presentation and extension layer**, not the domain model.

Sylius 2.0 replaced five foundations at once (template overrides → Twig Hooks, winzou → Symfony
Workflow, API Platform 2.7 → 4, Semantic UI → Bootstrap 5, SwiftMailer → Mailer); plugins do not
auto-survive, and paid "2.0 upgrade support" services exist — itself a signal. Shopware 6.5 → 6.6
moved Vue 2 → 3 such that *"a plugin that worked perfectly in 6.5 could render a blank screen in 6.6
without a single line of PHP changing"*; 6.6 → 6.7 moved Webpack → Vite with **no config building for
both**. Entity models, by contrast, are comparatively stable everywhere.

**The lesson for us:** the customisation surface is the thing to design for stability. Our pipeline
stages and `Criteria` object *are* that surface, and both are already flagged as public contracts.

Two further rules earned by other people's pain:

- **Publish a deprecation policy before you need one.** Medusa ships breaking changes in *minor*
  releases and developers explicitly asked for a backwards-compatibility policy that does not exist.
  Solidus's answer — deprecate while supporting across numerous releases — is what won it a fork.
- **Never do the v1 → v2 rewrite.** Magento M1 → M2 cost merchants $100k–900k; Medusa v1 → v2
  stranded plugins outright; no Shopware 5 plugin runs on 6. The mitigation is a **versioned API
  boundary that stays stable while internals are re-architected** — which our API-first rule already
  sets up, provided we treat the API as the contract and not the implementation.
- **Do not couple platform version to runtime version.** Magento 2.4.6 → 2.4.8 drags PHP 8.1 → 8.4,
  turning every upgrade into an infrastructure project — and that is *why* shops get stuck.

## The bespoke abstraction that must be bypassed at scale

Five cores, one wall. Shopware's DAL: a 500k-SKU import took **33 hours** through it and **under 3
hours** rewritten against DBAL directly — and Shopware's own docs concede the flexibility "come[s] at
the cost of performance". Magento's EAV: "every attribute added slows response 1–5ms". WooCommerce's
`wp_postmeta`: 10k orders → 500k+ meta rows, a query taking 20 ms at 500 orders taking **4 s at 50k**.
Sylius's eager-loading defaults: 5k taxons → 11.9k queries per page (1.x-era, largely fixed).

This is a direct warning about [data-sources.md](data-sources.md). Our seam is *narrower* than
Shopware's DAL — criteria in, IDs out, no write abstraction — which helps. But the lesson to adopt
explicitly: **make the escape hatch a documented first-class path, not an admission of defeat.** That
document already says a purpose-built source for one hard endpoint is the answer; this is the
evidence for why that must be normal rather than shameful.

## Observability of the extension mechanism

A cluster of complaints that is really one complaint: Magento's `setup:di:compile` failing without
naming the file it was processing (`-vvv` does nothing); Shopware's silently-failing storefront JS;
Magento's `around` plugins severing the chain by not calling `proceed()`.

**A compile step is survivable. One that cannot say what broke is not.** Our compile-time listener
sort must name the listener and the constraint when it fails — the "fail loudly on unknown targets"
rule from `listener-ordering.md`, extended to every seam.

## Admin extensibility is P0, not a nice-to-have

> **Corrected below.** This section originally cited a Saleor quote as a maintainer's admission of a
> gap. It is the vendor's *rationale* for the Apps system, not a lament, and Saleor's dashboard is
> more extensible than reported here — see "Two corrections to the first pass". The conclusion that
> admin extensibility must exist from version one survives; the evidence for it is now Medusa and
> Shopware rather than Saleor.

We have no admin at all yet (`priorities.md` puts it in should-have). That is fine, but **whatever we
build must be extensible without forking from its first version**, because this is precisely the
retrofit that does not work.

## Licence and governance risk beats technical complaint

The loudest exodus in the entire study was **not** technical. Shopware's March 2025 Fair Usage Policy
forces Community Edition shops over €1M GMV onto paid plans or lose plugin security updates, and
auto-installed a GMV reporting app collecting historical sales data — a 697-reply forum revolt.
Vendure relicensed MIT → GPLv3, which constrains agency reuse. Spree went BSD → AGPL → **back to
BSD** inside 18 months.

For a first-party core this is a risk we simply do not have, and it is worth stating in the design
rationale as a genuine advantage rather than leaving implicit. It also retro-justifies the OpenSearch
choice on the same grounds.

## Per-core notes worth carrying

- **Shopware's service decoration is praised** — decorated services inherit upstream changes, "the
  difference between plugins surviving updates and shops going down on patch day". Its *DAL* is the
  most-criticised component; the decoration model is the part to learn from.
- **Vendure has the mildest upgrade record of the nine**, and its v2 → v3 headline was a licence
  change rather than a rewrite. That correlation with its "best-architected" reputation is the
  strongest concrete support for the architecture thesis — though much of the praise traces to
  Vendure's own marketing, so treat the reputation as weaker evidence than the upgrade record.
- **Medusa** locked its whole API during a slow admin query (3,000 variants → ~4 minutes). Worth
  noting PHP-FPM's process-per-request model immunises us against that class of failure — *but
  FrankenPHP worker mode partially reintroduces it*, which is one more reason for the latency budget
  in `pipeline-hooks.md`.
- **Shoptet** — candid developer criticism is genuinely scarce (addon developers are contracted
  partners, which plausibly suppresses complaint). Hard limits found: **50k products**, **512 variant
  combinations per product**, 3 variant properties, 8 automatic imports; API gated to marketplace
  addon developers and *"not intended nor designed for public frontend use"*, so headless is out.
  Merchants describe the ceiling as *"zlatá klec"* — a golden cage.

**Conventions Shoptet's API shows, worth weighing for our own:** per-(addon × project) leaky-bucket
rate limiting with cost-proportional drops and a **live budget header on every response**; a
`423 Locked` idempotency guard; webhooks that are **metadata-only by default** with an honest
at-least-once, no-ordering contract; declared-and-approved capability scopes per addon; and a dated
breaking-change changelog. That list is a better specification for our own API conventions than
anything in the survey documents; where the core has since decided its own version, that decision
wins (the rate limit counts per account, by GCRA: [rate-limit.md](implementation/rate-limit.md)).

## Evidence gaps and corrections

**Corrected premises:** Saleor never relicensed away from BSD-3-Clause — the relicensing in this space
was *Vendure's* (MIT → GPLv3). And Magento's "two modules plugin the same method → conflict" story
does not hold; interceptors are sequenced by `sortOrder`, and the real hazard is an `around` plugin
not calling `proceed()`.

**Thin evidence, recorded as thin:** Sylius has almost no independent praise published (a 2025 Hacker
News thread drew *zero* comments) — absence of evidence, not evidence of dislike. Spree 4.x → 5.0 has
no first-hand upgrade account. Saleor's presumed Django N+1 problem could not be substantiated.
Vendure's architectural praise is mostly self-sourced.

## Follow-up: the four thin cores

A second pass targeted Sylius, Saleor, Medusa and Spree, which the first pass covered weakly.
**Method limit:** the session's search budget ran out partway, so Saleor, Medusa and Spree ran mostly
on direct fetches (GitHub API, HN Algolia, npm, docs) rather than search. That biases them toward
hard signals and away from blog and conference prose. **Spree's "why teams chose/left it" is
unsearched, not absent** — a real gap, not a finding.

### Sylius: the thin evidence is real, and it means something specific

Confirmed, not a search artefact. Attacked from Polish, Czech, dev.to, Hacker News, GitHub
Discussions and conference angles: **every Sylius HN submission across 2014–2025 has zero comments
and at most three points — nine stories, twelve years, not one discussion.** `"why we chose Sylius"`
returns zero results; so does `"migrated from Sylius"`. No Sylius talk in any SymfonyCon or
SymfonyLive schedule 2024–2026.

**The reading matters, and the first pass got it slightly wrong.** This is not dissatisfaction, and
the project is not unhealthy — release engineering is genuinely strong (1,483 commits in 52 weeks,
only 143 open issues, coordinated same-day security patching across **nine** maintained branches).

What is missing is an **unmediated developer community**. Every published voice is an agency selling
implementations. The practical consequence for us is concrete: **you cannot crowdsource answers to
Sylius problems.** There is vendor documentation, paid support, or the source — and nothing in
between. That is a real operational cost, distinct from code quality.

### The genuinely new Sylius finding: ownership

[multiple sources] cyber_Folks, a Polish hosting group, acquired PrestaShop for ~€55M, completed
**2026-02-18** — and **Sylius sp. z o.o. and BitBag were parties to the same transaction**, folded
into a holding company in which cyber_Folks took a **79% stake**. Sylius is now positioned as the
"custom" tier above PrestaShop's SMB tier. Sylius's own blog does not mention it.

Two of the three authors making recent Sylius commits are BitBag staff. So strategy is now set by a
hosting business whose other asset is a competing platform. **That is a materially different risk
profile from "small independent Polish open-source project"**, and it was invisible to the first
pass. It does not change our technical assessment of Sylius, but it does change what "we could always
switch to Sylius" would mean as a fallback.

### Two corrections to the first pass

**Saleor's dashboard quote was misread twice, and the correction matters.** "No way to affect the UI
of the Dashboard without forking it" was reported here first as a maintainer's admission of a gap. It
is neither a lament nor current: it is **the vendor's own rationale in the extension docs** for why
the Apps system exists — app extensions let you contribute UI *"without maintaining a custom
dashboard application fork."* [vendor-acknowledged]

The constraint is real but narrower than "you must fork": there are 40+ extension mount points and
homepage widgets (3.23), and **apps render in iframes labelled "Apps: …" by design**, because apps
"can never impersonate native Saleor UI". You can extend; you cannot white-label. That is a
deliberate boundary worth considering for our own admin — it trades seamlessness for honesty about
provenance.

**Medusa's variant problem is ~6× worse than reported.** The first pass cited 3,000 variants → ~4
minutes. The issue tracker shows degradation starting at **500+ variants → ~5s with an API-wide
lock**, and an 11-minute variant update filed four months *after* a fix round. Separately, one
production store runs **75k products / 350k variants** on v2 — but only after working around a
middleware building an `IN` clause with 75,000 IDs.

### Health signals worth carrying

- **Spree is alive and fast, but it is one person.** 2,348 commits in 52 weeks against Solidus's 381
  — and `damianlegawiec` authored **14 of the last 15 commits (93%)**. Solidus over the same window
  had seven distinct authors, top author ~33%. Spree ships ~4× the velocity at a bus factor of ~1.

  **Gap now closed** (this was previously "unsearched, not absent"). Over the last 90 days: Spree has
  **2 authors** (95 of 100 commits by one person) against Solidus's **12**; Spree has **no
  `GOVERNANCE.md`, no `CONTRIBUTING.md`, no `SECURITY.md`**, where Solidus publishes a 9.4 KB
  governance document, a core team, weekly stakeholder meetings and weighted voting.

  **Maintainer responsiveness is measurably poor:** all ten of Spree's most recently opened issues
  have **zero comments**, including a crash bug — *"Migrations crashing on MariaDB 11"* — open since
  2026-08-02. Support is Slack-only for Community, and SLA response is an Enterprise line item, so
  **responsiveness is literally the paid product.**

  **And the adoption corpus does not exist.** Four years of Hacker News (18 hits, no adoption
  write-ups), all 55 GitHub Discussions, dev.to and Medium produced **not one team publicly
  describing why they chose Spree or how it went**. 15,601 stars, 5,284 forks, no practitioner
  corpus. Every "why choose Spree" article is authored by an implementation agency selling the
  service. The highest-signal Discussions threads are the vendor's own release announcements, at zero
  comments each; genuine user threads are overwhelmingly *"How do you start the development
  server?"*.

  One correction to the note above: a **4.10→5.0 upgrade guide does exist** and does document
  breaking changes (Rails <7.2 dropped, `spree_auth_devise` dropped, and explicitly *"Completely new
  Admin Dashboard (old customizations unfortunately won't work)"*). It is the **release notes** that
  are pure feature marketing. The vendor admits the breakage but publishes no migration path, and
  nobody has publicly documented crossing that gap.

  Worth noting for our own risk register: Spree's Enterprise tier gates B2B — buyer organisations,
  approval workflows, price lists — but its docs say buyer organisations are *"coming in Spree 6.0"*
  for Community. **The paywall line is being actively redrawn**, which is the thing to watch in any
  open-core dependency.
- **Licence check, since the first pass got one wrong:** Spree is plain BSD-3-Clause, verified
  unmodified — **no AGPL move**, contrary to the earlier note. Copyright is now "Vendo Sp. z o.o.".
  Saleor remains BSD-3-Clause, both repos verified. Medusa remains MIT.
- **Saleor is well funded** — $8M seed extension, Feb 2024, Zalando-backed — and its Dashboard is
  very much alive (649 commits/52wk).

### The pattern across all four

**Healthy commits, absent conversation.** Every one of these four projects has strong hard signals and
near-zero organic developer discourse. That is the finding, and it generalises: for any of them,
evaluation has to come from reading source and issue trackers, because the peer community that would
normally answer "is this a good idea" does not exist at meaningful volume.

**Open-core gradients are visible in three of four**, all landing on developer and operations
surfaces first rather than commerce features: Medusa put its docs MCP server behind a $29/mo Cloud
tier and keeps RBAC/SSO Enterprise-only; Saleor's App Store is Cloud-exclusive; Spree sells an
Enterprise Edition with SSO and ERP. Sylius Plus at €14,900/yr is the same shape, longer established.
Only Solidus has no commercial gradient — and it is also the only one with a distributed bus factor,
at roughly a sixth of Spree's velocity.

That pattern is worth naming because **it is the shape of the risk we are avoiding by building
first-party**: the features that get enclosed first are the ones a developer needs, not the ones a
shopper sees.

---

# Merchants

**Coverage limits, stated first.** Reddit was unreachable here too. Shoptet's ideas board is dead,
Heureka has no Shoptet platform page, and the Facebook "Shoptet poradna" group — where current Czech
sentiment actually lives — is unindexed. Czech "Shoptet recenze" search space is roughly 90%
affiliate SEO, discarded. Two sources carried real merchant voice: **webtrh.cz** and
**vybrat-eshop.cz** (individual reviews are genuine; the aggregate score is marketing). And **"why we
left X for Y" is almost entirely migration-agency SEO** — the question flagged as most valuable is
the thinnest-evidenced, and the research withheld agency anecdotes rather than launder them.

## Shoptet's closure is business-model-load-bearing, on the record

A Shoptet Customer Care Consultant, replying publicly to a 3.0/5 review (vybrat-eshop.cz, 2022):

> *"Ohledně API zatím změny nechystáme, protože to bychom se bavili o zásadní změně celkového
> business modelu… Bez tohoto modelu bychom takové množství funkcí zákazníkům nabízet nemohli."*

No API changes planned, because that would mean changing the whole business model. **Withholding the
API *is* the add-on marketplace.** [single source, but vendor on record, verified verbatim]

This is worth knowing when weighing a closed platform: the limitation the shop experiences is not an
oversight awaiting a roadmap item.

## Add-on stacking is what makes merchants leave

Five independent Czech reviewers, 2022–2025 [multiple independent sources]. One migrating to Shopify
in 2025: *"Co by mělo být standardem, je v Shoptetu zpoplatněné přes externí doplňky – ročně tisíce
korun navíc jen za elementární funkce (**filtrace**, vlastní štítky…)"*.

**Filtering is a paid add-on on Shoptet.** That is our P0 and their upsell. Others in the same
cluster: *"bez některých doplňků není možné e-shop ani smysluplně používat"*, and *"Až po zaplacení
ostré verze se dozvíte, jaké základní funkce jsou nad rámec potřeba uhradit."*

Shopify shows the identical pattern from the other side: *"an app that would just add a few options
to sort collections and it was $299 a month"*, and *"Now apps want to be your partner like in
'Goodfellas.' They want a percentage of your business."*

**The durable differentiator is not a feature list but which operations sit in the core.** Every
vendor's "everything included" claim in this corpus was rebutted by merchants within a few years.

## Merchants measure cost in clicks × daily repetitions

The strongest-evidenced merchant finding [multiple independent sources], and it is not about
features:

> *"This change increased the required clicks by 50%"* · *"I'm doing this 24-25 times PER DAY"* ·
> *"The issue usually isn't one extra click by itself. It's how quickly small workflow changes start
> stacking"*

The best "fast admin" quote found in ~1700 Czech reviews is about a **competitor**, and it is
precisely about bulk editing — a merchant who left Shoptet for Upgates: *"Uživatelsky jednoduché **bez
exportů importů v excelu při hromadných úpravách** jednoduše na kliknutí."*

**Bulk editing is where every platform bleeds.** WooCommerce's own epic (Apr 2026) concedes
*"Inefficient bulk operations"* and *"Slow workflows for editing product data"* that *"often lead
merchants to rely on plugins or external tools"*.

## The inventory finding that is really an architecture finding

From a merchant thread on multi-store inventory sync [single source, but specific and mechanism-level]:

> *"apps assume inventory only changes via orders/transfers, then a warehouse person 'adjusts' a count
> and the delta orphans"* · *"If someone accidentally leaves an inventory column blank… the sync app
> immediately pushes that blank or zero state"* · *"Having to email a customer to apologize and cancel
> their order because the stock didn't actually exist completely ruins brand trust."*

Two mechanisms worth extracting: **bulk/CSV mutations travel a different code path than order-driven
ones**, and integrations that model only the order path corrupt data silently. And **blank ≠ zero** —
a partial-update semantic that has to be explicit or it is wrong by default.

## The admin audit: what every core gets wrong

A dedicated pass over each core's admin, verified in source where cloned.

### No core lets an extension add a column to a product list

The finding most directly load-bearing for us, and it is unanimous across all six open-source cores
examined: **not one of them lets a plugin add a column to a product list table.** Saleor's mount
points cover buttons, widgets and whole pages but no column or tab; Medusa's injection zones are
page-level before/after slots with none for a list column or an existing form; Spree and Vendure
offer registries for bulk actions and navigation, not columns.

That matters because **two of our confirmed requirements are column-shaped admin problems**: B2B
group pricing (a price per customer group is a column per group) and facets-as-categories (an
operator wants ingredient and skin-type visible while scanning a list). If the eventual admin cannot
grow a column without forking, those are exactly the features that will drive someone to rebuild it.

The API-side consequence lands now, not later: **whatever a list endpoint can return must be
selectable per request** — a plugin that adds a field must be able to get it into a list response
without the endpoint knowing about it. That is the `includes` half of the Criteria object from
`core-code-study.md`, and it is what makes a column possible in an admin we have not built yet.

### Every core has a blank-column data-loss class

The strongest finding, because it is **universal** rather than comparative — though the precise
mechanism differs per core, and the distinction matters for our own write API.

Shopware's is **vendor-acknowledged and unfixed**: an open epic concedes *"JSON fields (e.g., price
fields) and their extensions cannot be partially updated — a limitation inherited from the DAL"*, and
the underlying issue — omitting a column blanks the value — was **reopened in July 2026** as still
relevant. Fixing it is gated behind a DAL change and a major version. The same epic quantifies the
performance cost it cannot fix without breaking changes: **22 minutes for a 10k-product CSV import**,
measured in 2024.

**WooCommerce separates the two cases and still loses data.** Source-verified: an *omitted* column is
simply absent and therefore preserved — correct behaviour. But a **present-but-blank** cell is
coerced, and for stock the code is explicit: a blank stock cell **silently turns off stock
management** for that product. Historically a bulk sale-price "change to blank" set prices to **zero**.

That is the sharper version of the rule: it is not enough to distinguish *omitted* from *present*.
**A present-but-empty value must also be distinguishable from a deliberate clear**, or the safest
possible import — export, edit one column, re-import — is the one that breaks the shop.

Two more traps worth carrying into our own importer design, both about **what identifies a row**:
Medusa matches updates by product ID only, so a handle-keyed CSV **silently creates duplicates**
instead of updating; Spree matches by slug, and its own documentation warns that changing the slug
makes the importer *"treat the row as a new product and create a duplicate record"*. An importer's
match key is a contract, and both of these make it implicit.

This is the mechanism behind the merchant quote already recorded above: an import with a blank
inventory column pushing zeros, ending in *"having to email a customer to apologize and cancel their
order because the stock didn't actually exist."*

**Nobody has solved it, so we cannot copy a solution — we have to decide the semantics ourselves.**
`unset` and `null` must be distinguishable in the write API from the first version, because every
core that conflated them is now stuck behind a major release.

### The vendors tell you to build your own admin

Both headless cores state the boundary explicitly:

- **Saleor** has *no import mutation at all*, and `exportProducts` is **deprecated**. The vendor's
  position is that bulk data management belongs outside the Dashboard — a maintainer's response to a
  bulk-editing request was *"Is this a good candidate for an app?"* A `productBulkUpdate` mutation was
  proposed specifically to enable inline grid editing and **never shipped**.
- **Medusa** documents the line directly: *"You can't customize the admin dashboard's layout, design,
  or the content of the existing pages (aside from injecting widgets)"* [vendor-acknowledged]. And
  its injection zones are **deprecated as of v2.17.2**, so zone names are not stable across minor
  releases.

Medusa does ship a real bulk **stock** editor — a DataGrid with copy/paste and drag-fill (Jan 2025) —
so "no bulk editing" would be an overstatement, and so would "v2 dropped v1's bulk editor": v1's was
price-list-scoped, its v2 successor exists, and **neither version ever had a general product bulk
editor**.

What Medusa lacks is **multi-select anywhere in the product list** — no bulk category assignment, no
bulk status change, no bulk delete. Verified in source: the product list table defines per-row actions
only, with no row-selection state. A maintainer welcomed a PR for it in **April 2023** (*"already on
our radar… I'd be happy to accept a PR"*); a complete community PR arrived June 2026 and was **closed
unmerged with zero human comments**, and an accompanying RFC got zero replies. Three years, and a
search for open bulk-titled issues returns nothing — absent, not backlogged.

That matters more because of what sits next to it: **Medusa's CSV export is corrupt above 50
products** — an open bug, team-confirmed, where later batches infer their own field lists, making
exports *"non-importable without manual repair"*. Export→edit→import is the only bulk path available
given the missing multi-select, and it is broken.

Their import does get partial updates right for scalars — an omitted column is skipped and the
existing value preserved. But the relational fields did not: a 2025 bug erased **all categories and
all tags** on reimport, because an empty array was read as a deletion. Fixed for four fields; the
research flagged that variant prices and options still initialise their arrays unconditionally, the
same shape as the bug that erased tags — **a hypothesis from source reading, not a reported bug**,
and worth knowing before we design our own importer.

**This directly validates the API-first plan, and sharpens what it must deliver.** If a core's bulk
operations are only in its admin UI, then anyone needing more must rebuild the admin. Our answer has
to be that **bulk mutation is an API capability first**, so an admin — ours or someone else's — is a
client of it rather than the only place it exists.

### Who can actually bulk-edit prices and stock

Worth a plain table, because it is the capability merchants leave over and the marketing language is
unreliable in both directions:

| Core | Bulk price | Bulk stock | Import with updates |
|---|---|---|---|
| **Shopware 6** | ✓ | ✓ | ✓ but slow (22 min / 10k), refactor pending |
| WooCommerce | ✓ defective | ✓ defective | ✓ ID/SKU, blank-cell traps |
| Medusa | partial — price lists, buggy | ✓ | ID-only; handle silently creates |
| Spree 5 | ✗ | ✗ | slug-keyed, duplicate trap |
| Vendure | ✗ | ✗ | **create-only** |
| Saleor | ✗ | ✗ | **none, and export is being removed** |

**Shopware is the only core with genuine bulk price *and* stock editing** — its bulk-edit module
covers tax, price, purchase price, list price, advanced prices, stock, closeout, delivery time,
restock time, purchase limits, categories, properties, media and SEO fields, for products, orders and
customers. That corrects an earlier impression here that its bulk editing was narrow. Its real gap is
**variants**, open since March 2025.

The contrast is stark and worth stating: **the cores with the best architecture reputations —
Vendure, Saleor — have the worst bulk-data story**, and Saleor is actively removing export on the
grounds that data management belongs outside core. Architecture quality and operator ergonomics are
not the same axis, and a core can be admired by developers while being unusable by the person running
the shop.

### Admin extensibility, per core

- **Vendure** has the best extension story, but with real migration risk. The vendor statement is
  explicit and worth quoting rather than paraphrasing: *"The Angular Admin UI will not be maintained
  after July 2026… For new projects, use the React Admin Dashboard instead."* [vendor-acknowledged]

  Note what that is and is not. It is **a date, not a removal version** — no v4 release, milestone or
  roadmap issue exists, `@vendure/admin-ui` still builds and publishes at 3.7.2 with no npm
  deprecation flag, and 3.7.2 shipped on 2026-08-03, *after* the stated cutoff. So "maintenance mode
  with an end date" is supported; "dropped in v4" is not, and I should not have implied it. Both UIs
  are designed to run side by side, which is the recommended migration path.

  **Nothing carries over as code.** Custom form inputs, list columns, detail pages, navigation and
  bulk actions are each a rewrite from Angular components to React — and 3.6.0 additionally broke
  *existing* dashboard extensions by migrating Radix UI to Base UI, shipping a codemod to repair
  them. Vendure's own recommended migration route is AI-assisted, at 20–30 minutes per plugin.

  The performance finding is the non-obvious one: admin product search degraded to **5–10 seconds**
  because **each custom field on `Product` adds a SQL JOIN**. The scaling axis is *number of custom
  fields*, not row count — directly relevant to our two-tier extensibility decision in
  `core-code-study.md`, and an argument for the `jsonb` tier over real columns for anything not
  filtered.

  Also worth knowing before we design import: **Vendure's CSV importer is create-only** — no upsert,
  no idempotency, so re-importing duplicates products — and **no product CSV export ships at all**.
  Source-verified, and the documentation states neither way.
- **Spree 5** replaced Deface with a registry of partial injection points, navigation entries and
  table bulk actions — close to the right shape for us, and code-verified at v5.6.1. Two caveats.
  Old admin customisations **do not survive the upgrade** (the vendor says so; the previous admin
  package is deleted, not migrated). And its registry orders entries by **numeric `position:`** —
  precisely the pattern `listener-ordering.md` rejects. The closest existing implementation of the
  shape we want still reaches for magic numbers.

  Its bulk operations are narrower than the marketing implies: **status yes, category yes, price no,
  stock no** — absence verified in source. A genuine spreadsheet editor with copy/paste and fill-down
  exists but is wired into exactly one view, price-list editing. Easy to overstate from the release
  notes alone.
- **Shopware draws the sharpest line between two extension tiers**, and it is the most directly
  useful model found for our own admin. Apps get a **sanctioned SDK and an iframe**; plugins may
  *additionally* ship arbitrary Twig and JS overrides. The vendor states it plainly: for apps,
  *"all js files you provide in the `Resources/administration` namespace will be ignored"*
  [vendor-acknowledged] — discarded, not sandboxed.

  The asymmetry is not in the SDK, which is identical for both. It is that plugins have a second,
  unsanctioned channel — and **that channel is where the breakage lives**. Three vendor-acknowledged
  failures: plugins silently clobbering each other's Twig blocks (last loaded wins); a *legal minor
  version bump* in Twig making *"every admin render 500"*, with a documented failure class whose
  symptom is *"silent disappearance… no error at all"*; and a planned migration to native Vue blocks
  that will break existing Twig overrides outright.

  For us that is an argument to have **only the sanctioned tier**. The lesson from the storefront
  audit applies again: a channel that permits arbitrary override will be used for arbitrary override,
  and then cannot be changed.

### Two vendors converged on the same bargain, independently

Saleor and Shopware arrived at the same two-tier split without copying each other: **a sandboxed
declarative tier** (iframed apps, fixed mount points, manifest-declared capabilities) and **a
privileged in-process tier** (plugins with template and component override). Saleor's docs frame the
sandbox as extending *"without maintaining a custom dashboard application fork"*; Shopware's say
plainly that apps *"can't extend the Shopware Administration by means of freely overriding and
extending Administration components"*, and that an app's admin JavaScript is **ignored**.

**Neither tier lets an app add a list column or a form field.** Escaping the mount points means
writing in-process code in both.

That convergence cuts two ways for us, and both readings deserve stating:

- **For internal-plugins-with-full-access:** every mature core that tried a restricted extension
  model ended up unable to reach the datagrid, which is where operators actually work. Restriction
  bought upgrade-safety and cost reach.
- **Against it:** the reason both vendors built the sandbox is that the privileged tier is where the
  breakage lives — Shopware's own bug tracker shows Twig overrides silently clobbering each other and
  a legal minor version bump 500-ing every admin render.

The synthesis, and it is the one already reached from the developer research: **have one tier, and
make it sanctioned but genuinely capable.** The failure in both cores is not that they sandboxed —
it is that the sandbox could not express what operators needed, so a second, unsafe tier had to
exist. A sanctioned tier that *can* add a column removes the reason for the escape hatch.
- **WooCommerce's own epic** (opened April 2026, still open) concedes verbatim *"Slow workflows for
  editing product data"* and *"Inefficient bulk operations."*

### What the core must provide now

Our admin is "should-have" and does not exist. Three things must nonetheless be settled in the API
now, because each is a schema or contract decision rather than a UI one:

1. **Partial-update semantics** — `unset` ≠ `null` ≠ `clear`, distinguishable in the payload. Every
   core that got this wrong is stuck.
2. **An append-only stock ledger** rather than a mutable quantity. The documented failure is a
   warehouse adjustment orphaning a delta because integrations model only the order-driven path; a
   ledger makes both paths the same path.
3. **Bulk mutation as an API capability**, with the same events and validation as single-item writes.

## Gap closed: Shoptet's bulk editing, and two corrections

A dedicated follow-up settled the largest open question here — and corrected two claims recorded
above.

### In-admin bulk edit is narrow, and it is the real gap

Shoptet's own documentation enumerates the whole feature exhaustively [vendor documentation]:

> *"Pomocí hromadné editace můžete označené produkty mazat, měnit jejich viditelnost na e-shopu nebo
> přidávat příznaky."*

Delete, visibility, flags. That is all. **Price, stock, categories and parameters cannot be
bulk-edited in the admin at all** — the docs redirect to export/import for those:
*"Jakoukoliv informaci o produktech je také možné hromadně měnit pomocí exportu/importu."*

So the export→Excel→import round-trip is not a power-user escape hatch; **it is the only path for the
three fields a shop changes most often.** That makes the departing merchant's quote
(*"bez exportů importů v excelu při hromadných úpravách"*) a precise description of a real capability
gap rather than a grumble — and Upgates, the platform he moved to, bulk-edits price and stock
directly from the product list with relative operators (`*1.30` for +30%), marketed literally as
*"bez zbytečných kliků"* [vendor documentation, both sides].

### Correction: Shoptet's import semantics are correct

This is the one I had wrong. Shoptet documents exactly the three-state behaviour that
`priorities.md` argues for, in plain language [vendor documentation]:

> *"V případě, kdy sloupec není uveden, budou původní vlastnosti produktu zachovány. Pokud je sloupec
> uveden, ale prázdný, budou původní vlastnosti produktu přepsány prázdnými hodnotami."*

Omitted column → preserved. Present-but-empty → cleared. **Shoptet gets right what WooCommerce gets
wrong**, and my earlier framing — that every platform in this study loses data the same way — was too
broad. The universal claim holds for the open-source cores examined; Shoptet is the
counter-example.

The residual footgun is human, not technical: exports emit every column, so an accidentally-blanked
cell silently wipes a field. Shoptet's docs warn to delete empty columns before importing.

**Where Shoptet is genuinely weak, and worth beating:** the match key is the product code, and an
unmatched row **silently creates a new product** rather than erroring. A typo produces a duplicate.
That is the behaviour to improve on — explicit `update-only` / `upsert` / `create-only` modes, and a
dry-run diff reporting *"N update, M create, K unmatched"* before anything commits.

### Correction: the "8 automatic imports" figure was wrong

Recorded above as a limit; it is not. The 8 refers to **time slots for the nightly full import**
(00:00–07:00). The actual constraint is *update imports per day, by tariff*: Free/Basic 1×, Business
3×, Profi 6×, Enterprise 16× — and **shared across all feeds**
(*"Tato hodnota je však společná pro všechny feedy"*). The number of configured imports is unlimited.

That shared quota is the sharper constraint: on Business, three supplier feeds share three daily
windows — one update each.

Also confirmed: 50,000 products (Enterprise only; lower tariffs cap lower) and 512 variant
combinations. Partially refuted: 3 variant properties is extensible to 4, subject to the 512 ceiling.

### Tariff gating: filtering is paid, the API is priced out

Bulk import/export is effectively free (an add-on at 100 Kč/month, included from Basic upward). But:
**parametric filters require Business or above**, confirming the earlier finding; stock
synchronisation is Enterprise-only; and the **private REST API is Premium-only, from 12,000 Kč per
month** — API-driven bulk work is simply out of reach for a several-hundred-SKU shop.

The shape of that matters for us: bulk editing is free, but *filtering the list you want to bulk-edit*
is not. Selection gates the operation.

### The honest negative: there is no wave of merchant complaint

Stated plainly because it affects how the case for a better bulk editor is argued. The research
could **not** substantiate a body of merchant complaint specifically about bulk editing. The main
webtrh thread on Shoptet raises customisation cost, closed source and slow feature development —
nothing on bulk editing. One substantive negative review names paid filtering. The Facebook group
remains unreachable.

**The case for a better bulk editor is strong on documented capability, not on documented anger.**
Shoptet's own docs establish that price, stock and categories require a round-trip; a competitor's
docs establish that they need not. That is a better argument than a chorus, and it is the one we
have.

## Czech-specific gaps

From a *satisfied* seven-year Shoptet user (4.8/5), which is why it is credible: weak stock
management and **no product bundles**. Elsewhere: no automatic imports on lower tariffs, an
8192-character cap on the HTML editor forcing code to FTP, custom JS only via a banner hack, and
undocumented breaking API changes stranding a POS sync twice in two years — *"nemá kolega
aktualizované stavy na webu a bohužel prodává již prodané!!!"*

Also directly relevant to our B2B blocker: *"Custom pricing for certain customers is a nightmare on
shopify"*, and BigCommerce gates B2B price lists to its higher tiers. **Group pricing is a genuine
competitive gap across platforms**, not just this shop's requirement.

---

# Shoppers

Baymard figures are benchmarked research (21,000+ manually reviewed UX parameters, 170+ sites). One
caveat the research flagged: Baymard's `/blog/` is benchmarked, `/learn/` is marketing without sample
sizes — the two must not be cited interchangeably.

## Over-categorization: 75% of sites get this wrong, and it is our exact problem

[research, methodology] Categories silo products; users cannot compare across silos, must reapply
filters in each, and conclude products do not exist. **54% of sites wrongly implement attributes as
categories.**

Baymard's rule: **filters when products share attributes; categories when volumes are large and
attributes differ.**

This is the ingredient/skin-type situation exactly, and it says something stronger than our current
design does. Our model (`core-code-study.md`) lets a term be both a category and a facet — good. But
this finding says the *result set* must be one canonical list, with the category page as an entry
path that pre-applies a facet, **not a parallel branch of the catalogue**. Same list, same URL space,
same filters available. See the change below.

## Filtering expectations

- **Multi-select semantics:** OR within a facet, AND between facets is what users expect natively.
  14–15% of sites forbid multi-select, and where prevented *"participants abandoned filtering efforts
  entirely"*. 45% of test subjects combined multiple values within one facet. **This is exactly the
  disjunctive-facet counting requirement** from `core-code-study.md`, arrived at from the user side.
- **Jargon labels: 62% of sites do not explain industry-specific filters.** INCI names —
  "Niacinamide", "Tocopherol" — are precisely this failure mode, and our catalogue is full of them.
- **Thematic filters:** 20% of sites lack them; where present, **over 50% utilisation**. "For
  sensitive skin" is a thematic filter, and the shop already has that axis.
- **Filters for all displayed list-item info:** 38% fail — and it was 42% in 2015. Barely improved in
  a decade, because **the blocker is product-data harmonisation, not UI.** That makes facet quality a
  catalogue-model problem, which is where our plan already puts it.
- 34% break the browser back button on filter change.

**Hit counts: the research could not verify a benchmarked Baymard finding.** The often-quoted
"highest-impact improvement" line appears only on a marketing page. Recorded as sensible but weakly
evidenced — our justification for live counts rests on the audited shop demonstrably having them,
not on this. The firm engineering consequence stands independently: **counts must be recomputed
against currently-applied filters**, because a count leading to a zero-result page is worse than no
count.

## What the cores' storefronts actually ship

Reframed per the note at the top: not "what shoppers think of core X", but **does the core ship the
behaviour, or must every shop rebuild it?** Evidence is read from the cloned source, except Magento
(fetched) and Shoptet (closed — its row rests on the earlier live-storefront audit and is weaker).

**First finding, and it reframes the rest: five of nine ship no storefront at all.** Saleor, Medusa,
Vendure and **Spree** have no buyer UI in-tree. WooCommerce ships filter widgets but **places none by
default** — its stock product archive contains no filter block. So for most of these, "the default
storefront" is something each shop builds, and the measured site-level failure rates in the research
above are largely a record of that.

| Core | Multi-select | Disjunctive counts | Chips | Back button | Label ≠ value | Guest checkout |
|---|---|---|---|---|---|---|
| Sylius | ✗ no facets | n/a | ✗ | ✓ | partial | ✓ |
| Sylius + BitBag | ✓ | ✗ conjunctive | ✗ | ✓ | ✗ | — |
| Shopware 6 | ✓ | partial — off on render | JS-only | ✓ | ✗ UUID only | ✓ |
| Saleor | ✓ API | ✗ **no count API** | n/a | n/a | ✓ | ✓ |
| Medusa | partial | ✗ **no count API** | n/a | n/a | ✗ no attributes | ✓ |
| Vendure | ✓ API | ✗ **wrong** | n/a | n/a | ✓ | ✓ |
| **Spree** | ✓ | ✓ **correct** | n/a | ✓ | ✓ | deprecated/inert |
| WooCommerce | partial — AND default | partial | ✓ | ✓ | ✓ | ✓ |
| Magento | partial — search only | ✗ facet self-hides | ✓ best-in-class | ✓ | ✓ | ✓ |
| Shoptet | ✓ | ✓ | ? | ? | ✓ | ✓ |

### The disjunctive-count finding is worse than "most get it wrong"

**Only Spree gets it right**, and it does so explicitly — excluding the current option group from the
count query, with a comment stating the intent: *"selecting Blue still shows Red's true count."*

**Vendure gets it wrong in a way that makes multi-select unreachable.** Its count query and result
query share a WHERE clause, so unselected siblings **disappear rather than showing zero** — meaning a
shopper cannot add a second value even though the API nominally supports multi-select. Verified in
three separate strategy implementations, undocumented and untested. There is no ES plugin in-tree to
fall back on.

**Shopware has the machinery but not on the page.** Its exclude-own-filter logic exists, gated behind
a request parameter set only by two XHR endpoints — never by the listing render. And its *properties*
facet passes `exclude = false`, so it never self-excludes at all. Stock templates render no counts.

**Magento's facet erases itself:** pick a brand and that facet's item list is cleared outright, with a
source comment saying so.

**Saleor and Medusa have no facet-count API to get wrong.**

That is the strongest evidence yet for a decision already taken in
[core-code-study.md](core-code-study.md) — that disjunctive counting must be the **only** mode, not a
flag. Every core that made it optional ships the wrong behaviour by default.

### The three that are architectural

The audit's sharpest conclusion, and it maps directly onto our P0:

1. **Disjunctive facet counts** — a property of the query/aggregation seam, not of a storefront.
   Getting it wrong silently defeats multi-select entirely.
2. **Multi-select as the only semantics**, not a per-widget toggle. WooCommerce demonstrates that a
   configurable default of AND is the same as not having it.
3. **Facet value = canonical code + translatable label.** Spree, Vendure and Saleor model this;
   Shopware has only a UUID plus a name; the BitBag plugin actively destroys it by deriving keys from
   slugified labels — "Vitamin B-12" becomes "Vitamin B 12", and the key changes per locale.

**These three cannot be retrofitted** — they live in the query seam and the catalogue model, which is
why every core lacking them still lacks them. The remaining four (URL-first state, applied-filter
chips, zero-result prevention, guest checkout) are storefront work any competent shop can add later.

Point 3 independently confirms the label-vs-value decision recorded in `core-code-study.md`, from a
different direction: not "62% of sites fail to explain jargon" but "the plugin we admire corrupts the
key when it tries".

## Search

**56% of sites fail users' search needs.** By query type: **Symptom 37% fail** ("dry skin",
"redness" — our facet vocabulary), Feature 39%, Use Case 43%, and **Non-Product 66%** — shipping and
returns questions, the worst category measured and cheap to get right.

**Search vs browse, and this one supports our ordering:** the ubiquitous "30–50% use search" figure
is vendor-sourced. Baymard's own apparel study found **only 10%** of participants used search, and
only after browsing failed. **Faceted browsing before search is the right priority.**

## Checkout, for when we get there

The famous **70.22% abandonment** figure is a simple average of 50 studies spanning 2006–2025, several
by cart-recovery vendors. Quote it as a long-running average, never as a current rate.

Reasons, excluding those merely browsing: extra costs 40%, slow delivery 20%, card distrust 19%,
**forced account creation 18%**, checkout too long 17%. Average checkout has 23.48 form elements
against a recommended 12–14; **62% fail to make guest checkout prominent**.

For speed, the defensible citations are Deloitte 2020 (0.1s faster → +8.4% conversion) and Portent
2022 (−2.11% conversion per added second). The famous Akamai and Google figures are nearly a decade
old and vendor-interested.
