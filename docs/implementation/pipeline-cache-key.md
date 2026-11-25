# Viewer and cache key

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing `PipelineContext`, `Viewer` or `PipelineCacheKey`.**

## The pipeline knows who is asking, and the cache key says so

**`PipelineContext` takes a required `Viewer`.** That is what makes "a plugin narrows the
catalogue for a customer group at Resolve" writable at all — the motivating example for
Build-stage hooks ([docs/pipeline-hooks.md](../pipeline-hooks.md)), which could not be
expressed while a hook had no way to know who was asking.

**Required, never defaulted to anonymous.** Same reasoning as `createdAt` on
`IdentifiableEntity`: a default means a forgotten argument silently produces the anonymous
viewer, so the seam applies only where someone remembered it — and the failure that hides is a
response computed for an admin being served to a visitor.

**The viewer is a value carried through the context, never a service.** Under worker mode a
service that could answer "who is the current user" holds one request's identity into the next
one. `ViewerResolver` builds it once per request; nothing else may be asked.

**`PipelineCacheKey` is published, and nothing consumes it.** There is no response cache —
`docs/determinism-and-activation.md` still lists where one would live as open — so the key
exists as a *contract* whoever builds a cache cannot quietly omit the viewer from. Writing it
alongside the cache would make "does the viewer belong in it?" a detail competing with getting
anything cached at all, and the answer that ships is the convenient one. Three tests fail the
moment the viewer leaves the key. The shape `Idempotency-Key` was in until it was
implemented — which is the point of publishing a contract ahead of its mechanism: the header
started deduplicating without a client changing anything, and a cache key will start being
consumed the same way.

**Anonymous contributes a literal, not an absence.** Varying the key by viewer only when
authenticated is correct exactly as long as no hook varies an anonymous response — and a plugin
narrowing by a geo-IP customer group is what the seam exists to allow. It costs nothing: every
anonymous request shares the literal, so the cache does not fragment. A branch would rot; a
value that happens to be constant today cannot.

**The key includes the permission set, not just the identity.** Two administrators with
different roles may see different catalogues, so keying on the user id alone would serve one
the other's response. It is hashed inside `Viewer::cacheKeyPart()` — a key is not a place to
publish someone's entitlements, and the list is unbounded.

**Components are length-prefixed, not joined by a separator.** A separator makes two different
requests collide the first time any component can contain it: a locale cannot, a filter value
can, and the result is one page of the catalogue silently answering for another. Today's values
happen to be safe, which is exactly why it would go unnoticed until they were not.
`ProjectionCoordinates::canonical()` records the same lesson and solves it by encoding; this
counts, which no value can forge. A test crafts a filter value reproducing the markers a naive
join emits — the first version of that test used a value merely containing a colon, which
collides with nothing and would have passed against the broken encoding.

**Filters are sorted, sorting is not.** Naming filters in another order asks the same question,
so a key that varied would miss almost always while appearing to work; sort order *is* the
answer's order, so two orderings are two responses. Multi-select facet values and resolved
filters are sorted for the first reason — a facet is a set, and a resolved filter's position in
the list is set by which hook appended it, which is a graph the client does not control.

**Every sort in a cache key passes `SORT_STRING`.** PHP's default `SORT_REGULAR` compares
numeric-looking strings *numerically*, so `"1e2"` and `"100"` compare equal and keep their input
order — the sort then normalises nothing and one request produces two keys. It is reachable
from client input: a filter *name* is client-supplied, and PHP has already coerced a numeric one
to an `int` array key by the time it is sorted. Availability's values are non-numeric, which is
exactly why the first version of these tests passed against the broken sort.

**The locale is bounded before it enters the key, twice over.** A request's locale is now
negotiated against the served-locale table (see [locale.md](locale.md)), so a tag naming nothing this
shop serves arrives as the shop default and can no longer multiply entries — the bound a client
can actually reach. The shaping in `PipelineCacheKey` is the second one, for a context nothing
negotiated: an import, a console command, a plugin resolving a locale of its own. Anything not
shaped like a language tag collapses to one bucket, which is correct rather than merely cheap:
such a request gets the shop's default translation anyway. Currency needs no such guard, because
the provider already refuses one the shop does not price in.

**That shaping accepts both separators, and the hyphen is the one that matters.** A locale
arrives spelled as the table stores it, so accepting only Symfony's underscored canonical form
would pool every *served* regional locale — `de-AT` — into the same bucket as unparseable junk,
serving one Austrian response to a German one. The underscore stays accepted so a context built
straight from a raw negotiation result is not silently pooled either.

**The key is not hashed.** It reads as itself in a cache dump and in a failing test, and
hashing belongs to whatever store arrives, which may have its own length limit. Doing it here
would trade a diagnosis for a checksum before anyone needed one.
