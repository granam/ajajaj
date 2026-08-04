# ajajaj

A new e-shop core, built from scratch.

## Why

A Czech cosmetics e-shop currently runs on Shoptet. Shoptet is a hosted,
closed platform: what it does, it does adequately, but everything it does not do is unreachable.
We cannot extend the domain model, we cannot own the data layer, we cannot deploy our own logic,
and we cannot grow the shop past the ceiling the platform sets.

This project replaces that core. The first goal is a full migration of that shop off Shoptet
onto software we control. The second goal — deliberately kept in view from day one, but never at
the expense of the first — is that the result is a *generic* e-shop core, not a single shop that
happens to be bespoke.

Those two goals conflict often. The rule when they do: **the shop wins, but the shop-specific
part goes into a plugin.** A feature that only this shop needs must not become a shop-specific
branch inside the core. That constraint is the whole reason for the plugin architecture below.

## The shop we must replace

Design decisions are anchored in a real catalogue, not an abstract one. The shop sells
cosmetics: several hundred SKUs across skincare (cleansers, toners, essences,
serums, masks, eye creams, moisturisers, sunscreens, ampoules), body and hair care, decorative
cosmetics, fragrances, gift sets and supplements.

What that catalogue demands of the core:

- **Faceted browsing is the primary navigation, not an add-on.** Products are found by active
  ingredient (collagen, snail mucin, hyaluronic acid, bakuchiol, retinol, niacinamide, vitamin C,
  peptides, ginseng, green tea, aloe, oils), by skin type (dry, oily, acne-prone, combination,
  sensitive, normal), by concern (anti-wrinkle, brightening, hydrating), and by brand — combined
  freely. A product carries many independent parameters and belongs to many taxonomies at once.
  This rules out a design where categories are a single tree and parameters are an afterthought.
- **Multi-currency from day one.** Three currencies are already live, with prices shown side
  by side.
- **Variants** with per-variant price and stock.
- **Gift sets** — a sellable product composed of other products.
- **B2B alongside B2C.** Part of the catalogue is restricted to cosmeticians with a trade licence:
  verified customer groups, group-specific pricing and visibility.
- **Promotions** — a permanent sale section, free shipping above a threshold.
- **Customer reviews.**
- **Editorial content** — bestseller lists, new arrivals, curated selections.

Anything the current shop does that the new core cannot do is a migration blocker. Before we cut
over, that list must be empty. Building that list precisely — clicking through the live shop and
its admin, not guessing — is the first task of the project.

## Markets

Czech Republic now. **Poland and Germany later** — and "later" is a design constraint today, not a
future rewrite. Multi-language, multi-currency, per-country tax rules, per-country legal texts,
country-specific carriers and payment methods are structural from the start. Retrofitting
localisation into a core that assumed one country is the single most expensive mistake available
to us, so we do not make it. What we *do* defer is the content and integration work per market —
translations, PL/DE carriers, local payment gateways — not the model that has to hold them.

## Technical direction

Decided:

- **API-first, strictly.** The core exposes an API and nothing else. There is no rendering in the
  core, no template layer, no "and also a controller that returns HTML". Every consumer — the
  storefront, the admin UI, mobile, feeds, integrations, an LLM agent — is a client of the same
  API on the same footing. This is what makes the core reusable, and it is the decision most
  easily eroded by one convenient exception. There are no convenient exceptions.
- **Symfony** as the framework.
- **PostgreSQL** as the primary datastore.
- **FrankenPHP** as the runtime (worker mode; long-lived processes, not per-request boot).
- **Valkey** for cache, sessions and queues — preferred over Redis for licensing.
- **Elasticsearch** for catalogue search and faceted filtering. Given the ingredient/skin-type
  faceting above, search is a first-class subsystem, not a bolt-on over SQL `LIKE`.
- **Docker** for development and deployment.

Open:

- **Frontend tooling is not decided.** Deliberately. The API-first rule means this choice is
  reversible and can be made late, on evidence. It must not be made by accident — no core code
  may assume a particular frontend.

## Plugin architecture

Plugins must be **activatable on the fly** — enabled or disabled on a running shop without a
redeploy. That is a strong requirement and it shapes everything: no compile-time plugin
registration, no container rebuild on toggle, clean activation/deactivation lifecycle including
what happens to data a deactivated plugin owns.

Plugins extend the core through defined extension points: the domain model, the API surface, the
admin UI, checkout steps, pricing and promotion rules, payment and shipping methods, and events
throughout the order lifecycle. Everything specific to the shop is a plugin. If we cannot
express one of its requirements as a plugin, that tells us an extension point is missing — and
the fix is to add the extension point, not to special-case the core.

## Feature scope

The feature list is to be built carefully and explicitly, in three tiers:

- **Have-to** — the migration blockers. The shop cannot leave Shoptet without these.
- **Should-have** — expected of any serious e-shop; their absence is felt quickly.
- **Nice-to-have** — real value, but they wait.

That list does not exist yet and this README does not invent it. It will be assembled from:

1. **An audit of the live shop and its Shoptet admin** — the authoritative source for "have-to".
   Every feature in use, including the unglamorous ones (invoicing, feeds, EET/receipts, exports,
   accounting handover, Heureka/Zboží/Google Shopping, package tracking, e-mail templates), gets
   written down.
2. **Sylius**, as the reference for how an extensible PHP e-shop core is structured — its domain
   model, its plugin approach, and equally where it hurts.
3. **A deliberate survey of e-shop platforms neither of us has used.** We know Shoptet and Sylius
   well; that is precisely the risk. Two reference points make it easy to mistake "how those two
   do it" for "how it is done". Reviewing others — Shopware, Sylius' peers, Saleor, commercetools,
   Medusa, Spree — is how we find the requirements our own experience does not contain.

Until that audit is done, no scope is committed here.

## Status

Nothing is built. The repository is empty by design: this README is the intent, written before
the first line of code so that the intent is the thing we argue with, not the code.

Next: audit the shop and its Shoptet admin, and turn it into the tiered feature list.
