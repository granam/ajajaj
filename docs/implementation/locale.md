# Locale negotiation

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing how a request locale is chosen.**

## Locale: negotiated against the table, and spelled the way it is stored

**A request's locale is `RequestedLocale`, never `getPreferredLanguage()` called bare.** Three
endpoints each spelled the negotiation themselves and all three were wrong the same way, which
is the argument for the seam rather than a helper: a deployment reading its locales from
somewhere else re-points one service and the call sites do not change.

**The served-locale list is what the tag is matched against.** Taken raw, `Accept-Language` is
echoed back whatever the client wrote, so a tag naming no locale this shop serves became a
locale in its own right — `pl-PL` matched no `locale` row and no translation, and fell to the
shop default *past the Polish text it had asked for*. `Accept-Language` is a list of
alternatives, so a client sending `pl-PL,pl;q=0.9` has said in so many words that plain Polish
will do, and was answered in Czech anyway. The list also settles `*`, which RFC 9110 §12.5.4
defines as **no** preference: as a literal locale it made every such response disclose a
fallback from a language nobody had requested.

**Matching alone is not enough — the separator has to be put back.** Symfony canonicalises a
negotiated tag to its own internal spelling, which uses an underscore, and it does so whatever
the supported list is spelled like; verified, not assumed. Locales are stored hyphenated,
because BCP 47 uses a hyphen and so do `Accept-Language` and `Content-Language`. So the hyphen
is the published form and the underscore is an implementation detail that must not escape into
the model — `str_replace` on the way out, rather than storing locales underscored.

The two halves fail differently and both must hold. Without the list, a regional tag reaches
nothing; without the `str_replace`, a **served** regional locale reaches nothing — `de-AT` is
the case, and it ships in `LocaleFixtures` precisely so the parent chain is visible in
development, which is exactly what was unreachable.

**`Request::getPreferredLanguage($served)` is not the mechanism, and this is the trap worth
recording.** It looks like the whole answer and is the obvious way to write this. Two things
make it wrong, both verified against Symfony 7.4's source rather than inferred:

- **It never reports a miss.** Both its exits are `return $locales[0]`, so an unmatched request
  is answered with whatever row `findAll()` returned first — an order PostgreSQL does not
  promise. A re-seed, a restore or a shop whose default is simply not the oldest row then
  serves the entire anonymous catalogue in another language, as a well-formed 200. The first
  version of this passed its own wildcard and unknown-tag tests purely because `cs` happened to
  be row one; the fixtures now put the default deliberately *not* first, so that coincidence
  cannot pass again.
- **It matches with `str_starts_with($served, $combination)`**, which is directional: a served
  `de-AT` matches a client asking for plain `de`, handing Austrian text to a German client and
  skipping the `de-AT → de → default` hop the chain exists to make deliberately.

So the tag is narrowed to its base language here, longest form first, and a miss is a miss —
the shop default is a decision, not a table row. Persist the default **last** in whatever
seeds locales, so a reintroduction of first-row-fallback cannot pass the tests by coincidence
the way the first version of this did. Not every existing seeder does.

**`q=0` is a refusal, and narrowing must respect it**, the same reading `Accept` already gets.
`getLanguages()` leaves such an entry out in Symfony 7.4.27 (7.4.24 still ranked it last), but
that alone is not enough: `pl-PL, pl;q=0` narrows to the one language the client refused. The
rejected tags have to be read back *through* `getLanguages()` rather than off the raw header,
because Symfony canonicalises on the way through and a comparison against the raw spelling misses
whatever it rewrote — `de_AT;q=0` arrives as `de-AT`, `de-AT-1996;q=0` loses its variant subtag,
a grandfathered `i-cherokee;q=0` loses its prefix. Each is a rejection that then matches nothing,
so the refused language is served as soon as another tag leads to it (`de-AT-1901, de_AT;q=0`):
the failure the whole check exists to prevent, reached through the check itself.

**A cache key must fold the spellings it accepts, not merely admit them.** Widening
`PipelineCacheKey`'s shaping to take a hyphen made `de-AT`, `de_AT` and `DE-at` three keys for
one response — the multiplication that method exists to bound, caused by the method itself. It
normalises now. Accepting a wider alphabet and normalising are one change, never two.

**One reader of the locale table, shared.** `ServedLocales` owns it, and both the chain walker
and the negotiator ask it. Two caches of one table go stale independently, and a request
negotiated against locales the chain no longer knows resolves past a translation that exists —
the same silent wrong-language 200 the worker-mode reset exists to prevent, arrived at from a
second direction. `reset()` lives there now rather than on the resolver, which holds no state
at all.
