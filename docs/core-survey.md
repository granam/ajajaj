# Survey of e-shop cores

Item 3 of the feature-scope sources in the README: a deliberate review of platforms we have not
used, so that "how Shoptet and Sylius do it" is not mistaken for "how it is done".

This is a **first pass from documentation only**. Nothing here has been verified by running the
software, and where the docs were silent that is recorded as silent rather than guessed. It feeds
the *should-have* / *nice-to-have* tiers and the extension-point design. It does **not** decide
the have-to tier — the audit of the shop on Shoptet does that
([shoptet-audit.md](shoptet-audit.md), whose admin half is still missing), and it is still the gating task.

Every load-bearing claim is sourced in [Sources](#sources) at the end, tagged `[S1]`…`[S8]`.
Two strengths of evidence are distinguished, and the difference matters when acting on any of it:

- **[read]** — the linked page was fetched and read. Quotations and specifics are from the page.
- **[search]** — the claim comes from a **search-result summary**, not from reading the page.
  Directionally reliable, but do not treat details as verified. Re-read the page before any
  decision rests on it.

All sources consulted 2026-08-04.

## Who is in scope, and why

Known already, and therefore not surveyed: **Shoptet** (the rich platform the audit studies, source
of "have-to") and **Sylius** (our structural reference).

| Core | Stack | On the list because |
|---|---|---|
| Shopware 6 | PHP / Symfony | Closest peer — Symfony, and the only core with a genuinely runtime extension model |
| Saleor | Python / GraphQL | API-first held strictly, the rule we also committed to |
| commercetools | SaaS, headless | Commercial headless reference; the price model is directly relevant |
| Medusa | Node / TypeScript | Modular commerce modules, modern extension points |
| Spree | Ruby on Rails | Long-lived extensible core; separates three kinds of "attribute" |
| Vendure | Node / TypeScript | Plugin-first design, explicit about its compile-time boundary |
| Magento / Adobe Commerce | PHP | The canonical attribute/faceting model, and the canonical extension cautionary tale |
| WooCommerce | PHP / WordPress | Dominant by count — surveyed for expectations and as a data-model warning |

## Scope decision: internal plugins only, for now

**Only first-party plugins are supported. They run in-process with full access to everything.
Third-party plugins are out of scope until we decide otherwise.**

This is what makes the survey's central tension (below) survivable rather than blocking. Every
mechanism the other cores built to constrain plugins — sandboxing, out-of-process apps, narrow
enumerated extension points, permission manifests — exists to defend a core against code its
authors do not control and cannot review. We control and review every plugin we ship, so we do
not need those defences yet, and building them now would be paying a large architectural cost
for a threat we do not have.

What this decision buys immediately: plugins can be ordinary PHP, registered the ordinary way,
with real access to the domain model, the container and the API surface. That is by far the
cheapest thing to build and the most pleasant thing to write against.

**What it does not do is make the runtime-activation requirement go away**, and this is the part
worth being precise about. The README's requirement was never *only* about untrusted code — it is
that a plugin can be toggled on a running shop without a redeploy. Trust and lifecycle are
independent axes:

| | Trusted (ours) | Untrusted (third-party) |
|---|---|---|
| **Compile-time registration** | Where this decision puts us today | — |
| **Runtime toggle** | Still an open design question | The case every surveyed core solved by going out-of-process |

Dropping third-party support removes the *sandboxing* problem entirely. It does not remove the
*runtime activation* problem, because that one is about the container, the cache and the schema,
not about trust. Section "The finding that matters most" below should now be read as: the
out-of-process column is no longer a route we need, but its warning about what compile-time
registration costs still applies to us.

**Two things to keep in view rather than act on.** First, if third-party plugins ever come back
into scope, the boundary is enormously cheaper to introduce early than to retrofit onto plugins
written assuming total access — so it is worth knowing which extension points we would have to
narrow, even while we do not narrow them. Second, "full access to everything" and the README's
worker-mode constraint interact: anything holding per-request state in a static or a long-lived
service leaks into the next request, and a plugin with full access can do that as easily as the
core can. Trusted does not mean careful.

## The finding that matters most: runtime activation

Our hardest requirement is plugins **activatable on the fly, without a redeploy**. The survey's
clearest result is that **almost nobody does this with in-process code**, and the one core that
does it convincingly did so by giving up in-process code entirely.

| Core | Extension unit | Runtime toggle without redeploy? | Source |
|---|---|---|---|
| Shopware | App (out-of-process) | **Yes** — installed/activated via CLI or admin; metadata lives in the DB, not on disk | `[S1]` `[S2]` [read] |
| Shopware | Plugin (in-process PHP) | Partly — uploaded as ZIP and activated from the admin, but it is core-resident PHP | `[S3]` [search] |
| Saleor | App (out-of-process) | **Yes** — apps are API/webhook clients; explicitly *no* monolithic plugin architecture | `[S4]` [search] |
| Vendure | Plugin (in-process TS) | **No** — compile-time registration in `VendureConfig`, plus rebuild and DB migration | `[S5]` [read] |
| Medusa | Module (in-process TS) | **No** — registered in `medusa-config.ts`; docs silent on toggling, structure implies rebuild | `[S6]` [read] |
| Spree | Extension (Rails engine/gem) | **No** — gem-level, loaded at boot | `[S7]` [search] |
| Magento | Module (in-process PHP) | **No** — `setup:upgrade` and DI compilation | — *(general knowledge, unsourced)* |
| WooCommerce | Plugin (in-process PHP) | **Yes** — but achieved through a hook system with no isolation, and the data model to match | `[S8]` [search] |

**Two rows are weaker than the rest and should not be relied on without checking.** The Magento
row is general knowledge with no source consulted at all. The Medusa row is an *inference*: the
docs read did not discuss runtime toggling, and "requires rebuild" is deduced from config-file
registration rather than stated. Spree and WooCommerce rest on search summaries only.

Two viable shapes, and they are not a spectrum — they are a fork:

1. **Out-of-process apps** (Shopware apps, Saleor). Runtime activation is easy because nothing is
   loaded into the running process. The cost is severe: **no third-party code runs in our process
   at all.** Shopware's ADR `[S1]` [read] is explicit that this was a security decision for
   multi-tenancy — it states third-party backend code "has to run on third party servers, that
   communicate over the api with the shopware server" — and it forced them to invent narrow,
   enumerated extension points (action buttons, iframe-embedded admin modules, custom fields,
   webhooks) precisely *because* arbitrary code was off the table.
   **Given the internal-plugins-only decision above, this route is no longer one we need.**
2. **In-process plugins** (everyone else). Full power, no runtime toggle. **This is where we now
   are** — with the open question of how much runtime toggling we can add back.

WooCommerce is the third shape: in-process *and* runtime-toggleable, paid for with no isolation
whatsoever. Note that with internal-only plugins the *isolation* half of that objection no longer
applies to us — but WooCommerce remains a warning for its **data model**, which is a separate
criticism and still stands (see faceting below).

**Consequence for us.** The tension is narrower than it was, but not gone: in-process plugins with
full access are settled, and the remaining question is purely mechanical — what does it take to
activate one on a running shop when it may contribute services, routes, entities and schema? That
is a Symfony container/cache/migration question, and it is a better-shaped spike than the original
open-ended one.

### Lifecycle of plugin-owned data

Shopware is the only surveyed core with a documented, opinionated answer, and it is directly
reusable **regardless of the internal-only decision** — it is about data, not trust `[S9]` [search]:

- A `keepUserData` flag on uninstall. If set, the plugin must not delete what it persisted.
- The guidance is **deactivate, do not delete**. The documented example: a plugin-registered
  payment method that was used in real orders — deleting it leaves those orders broken.
- A rule for install: only create data that can be safely activated/deactivated independently;
  create the entity on `install()`, keep it inactive until `activate()`.

This one rests on a search summary of the plugin-lifecycle page, not a direct read. The shape is
clear enough to design against; verify the exact API before implementing it.

That maps onto our open question of "what happens to data a deactivated plugin owns" better than
anything else found. The orders-referencing-a-removed-payment-method case is one we will hit.

## Catalogue and faceting

Our catalogue demands many independent parameters and many simultaneous taxonomies — the README
rules out a single category tree with parameters bolted on. How the others model it:

- **Magento** `[S10]` [search] — EAV with attribute sets. Filterability is an attribute flag
  (`is_filterable`), and facet counts come from the search engine's aggregation buckets rather
  than from SQL. The shape is right; the EAV storage cost is the well-known problem *(the storage
  cost is general knowledge, not from the source)*.
- **Saleor** `[S11]` [read] — the most interesting model surveyed. Attributes are typed (12 types:
  dropdown, multiselect, numeric *with units*, boolean, date, swatch, rich/plain text, file, and
  **reference** attributes pointing at other products/variants/pages/collections/categories).
  Attributes attach to a *product type*, which is reusable across products. Critically, Saleor
  **separates attributes from metadata**: attributes are "intended to be filled in by people",
  strictly typed and schema-validated; metadata is untyped key-value "designed for programmatic
  use" by apps and integrations. We should steal this distinction outright — it is exactly the
  line that blurs first under integration pressure.
- **commercetools** `[S12]` [search] — product types carry the attribute definitions; data is
  reused across brands, channels and markets without duplication.
- **Spree** `[S7]` [search] — separates *option types* (variant-defining: colour, size) from
  *properties* (descriptive) from *taxonomies* (classification). Three distinct concepts where a
  naive model has one. Worth adopting: our ingredient/skin-type/concern facets are properties,
  brand is a taxonomy, and volume/shade are option types — collapsing them would be a mistake.
  *(The three-way split is sourced; the mapping onto our catalogue is our own judgement.)*
- **WooCommerce** `[S8]` [search] — the counter-example. Products and attributes live as key-value
  rows in `wp_postmeta` (an EAV in disguise); the source states a 2 000-product store reaches
  200 000+ rows "most of them queried on every page load", and that the ecosystem's fix is flat
  lookup tables plus High-Performance Order Storage. This is the concrete justification for our
  Elasticsearch-first decision, and for not treating search as a bolt-on over SQL.

## Pricing, B2B and markets

**commercetools has the model we should copy** `[S12]` [search]. A single SKU carries multiple
prices, each scoped by currency, country, customer group, channel and validity period. That one
structure answers
three of our requirements at once — multi-currency (three currencies side by side), B2B
group-specific pricing for verified cosmeticians, and per-country pricing for the PL/DE
expansion — without a special case for any of them. The *validity period* dimension additionally
covers the permanent sale section and time-boxed promotions.

Related, also from commercetools: **Stores** (one per storefront/region, carrying its own
locale/currency/regional rules) and **Business Units** for B2B, with per-unit assortments and
pre-negotiated prices. Our B2B need is simpler than business units — a verified customer group
with its own visibility and pricing — but the customer-group dimension on the price is the part
we need on day one, and it is cheap to include now and expensive to retrofit.

Saleor solves the same problem with **channels**; commercetools' scoped-price model is the more
directly transferable of the two.

## Gaps in this pass

Recorded honestly, to be closed before this survey is treated as complete:

- **Magento** — read only for its attribute/faceting model. Its module system and upgrade pain
  (the cautionary half of why it is on the list) was not examined.
- **Medusa** — the docs consulted did not cover module links or runtime toggling; the "requires
  rebuild" reading is inferred from the config-file registration, not stated. Its module-links
  feature, which is the interesting part, is unexamined.
- **Spree** — surveyed at feature level. Its "Events and Dependencies over Decorators" extension
  guidance sounds directly relevant to our extension-point design and deserves a proper read.
- **Shopware app scripts** — a sandboxed in-process escape hatch for out-of-process apps.
  **Deprioritised by the internal-plugins-only decision**: its whole purpose is letting *untrusted*
  code run synchronously, which is not a problem we have. Revisit only if third-party plugins
  come back into scope.
- **Sylius' pain points** — the README asks specifically for "where it hurts". Searching returned
  promotional material rather than critique; this needs a different source (conference talks,
  GitHub issues) and is better answered from our own experience than from the web.
- **How Symfony itself supports runtime-toggled bundles** — now the most relevant open question,
  and it replaces app scripts at the top of the list. Container compilation, cache invalidation,
  route and Doctrine-mapping refresh on toggle, all under worker mode.
- Nothing here covers the unglamorous half — invoicing, accounting handover, Heureka/Zboží/Google
  feeds, package tracking, e-mail templates. That is the Shoptet audit's job, not this survey's.

## Sources

All consulted 2026-08-04. `[read]` = page fetched and read; `[search]` = search-result summary
only, details unverified.

| # | Source | Used for |
|---|---|---|
| `[S1]` | [Shopware ADR: implement app system inside platform](https://developer.shopware.com/docs/resources/references/adr/2020-08-12-implement-app-system-inside-platform.html) [read] | Why apps exist alongside plugins; no third-party PHP in-process; enumerated extension points; app metadata in DB not filesystem |
| `[S2]` | [Shopware app base guide](https://developer.shopware.com/docs/guides/plugins/apps/app-base-guide.html) [read] | `app:install --activate` / `app:activate`; activation from the admin; cache clear may be needed |
| `[S3]` | [Shopware apps vs plugins (BitBag)](https://bitbag.io/blog/comparing-shopware-apps-and-plugins) [search] | Plugin ZIP upload and instant availability on activation. **Third-party blog, not Shopware docs** |
| `[S4]` | [Saleor apps overview](https://docs.saleor.io/developer/extending/apps/overview) [search] | Apps as technology-agnostic webhook/API clients; "no monolithic plugin architecture"; 160+ webhooks; local vs external apps |
| `[S5]` | [Vendure plugin guide](https://docs.vendure.io/guides/developer-guide/plugins/) [read] | Compile-time registration in `VendureConfig`; extension points; rebuild + `npx vendure migrate` required |
| `[S6]` | [Medusa modules](https://docs.medusajs.com/learn/fundamentals/modules) [read] | Module = domain package; registration in `medusa-config.ts`; **docs silent on runtime toggling** |
| `[S7]` | [Spree architecture](https://spreecommerce.org/docs/developer/core-concepts/architecture) + [option types vs properties vs taxonomies](https://groups.google.com/g/spree-user/c/BScwKAbrQ3U/m/bOIgKJpuC6AJ) [search] | Rails-engine extensions; the three-way attribute split; "Events and Dependencies over Decorators" |
| `[S8]` | [wp_postmeta and WooCommerce performance (TurboPress)](https://www.turbopress.pro/blog/woocommerce-postmeta-performance) + [enterprise WooCommerce architecture (Webkul)](https://webkul.com/blog/enterprise-woocommerce-architecture/) [search] | postmeta EAV storage; 200 000+ rows at 2 000 products; HPOS and lookup tables as the fix. **Third-party blogs** |
| `[S9]` | [Shopware plugin lifecycle](https://developer.shopware.com/docs/guides/plugins/plugins/plugin-fundamentals/plugin-lifecycle.html) [search] | `keepUserData`; deactivate-don't-delete; the payment-method-in-real-orders example |
| `[S10]` | Magento_LayeredNavigation module reference, `https://developer.adobe.com/commerce/php/module-reference/module-layered-navigation/` (404 when checked on 2026-12-06) + [layered navigation internals (gist)](https://gist.github.com/ProcessEight/b7c242a7177c455efbd076ca0cf06bef) [search] | `is_filterable`; `FilterList`/`FilterableAttributeList`; faceted data from search-engine buckets |
| `[S11]` | [Saleor attributes overview](https://docs.saleor.io/developer/attributes/overview) [read] | The 12 attribute types; product-type attachment; the attributes-vs-metadata distinction and its quoted rationale |
| `[S12]` | [commercetools product data modeling](https://docs.commercetools.com/foundry/best-practice-guides/product-data-modeling) + [store modeling](https://docs.commercetools.com/foundry/best-practice-guides/modeling-stores) + [company-specific pricing](https://docs.commercetools.com/tutorials/company-specific-products-pricing) [search] | Scoped prices (currency/country/customer group/channel/validity); Stores; Business Units |

**Not sourced at all**, and flagged as such above: the Magento module/`setup:upgrade` row, and
the EAV storage-cost characterisation. Both are general knowledge, neither was checked.

A note on `[S3]` and `[S8]`: these are third-party blogs rather than vendor documentation. They
are the weakest evidence in this document. `[S8]`'s specific figures in particular are one
vendor's marketing for a performance product, and the numbers should be treated as illustrative.
