# The write API: verbs, omission semantics, and the shape of a body

The API was read-only until this document. `GET /products` and `GET /products/{code}` were the
only routes, and three pieces of the error contract — the `errors` array, `given.pointer`,
`RequestHasSeveralProblems` — were built for writes and had never carried one.

This settles the verb question before the first write endpoint rather than after, because the
decision collides with one already taken for imports and the collision is silent.

## The collision

`docs/priorities.md` commits to three-state partial-update semantics, the rule Shoptet also
documents for imports: **`absent` ≠ `empty` ≠ `explicit clear`**. An omitted column preserves the
value, a present-but-empty column clears it. That was reasoned about for CSV imports, where a column
is either in the file or not.

**PUT contradicts it.** PUT is full replacement, so an omitted field means "unset it" — the
opposite of the import rule. Offering both gives one product two write paths whose omission
semantics disagree, which is precisely the silent-data-loss class that document convicts
WooCommerce of: a merchant who exports, edits one column and re-imports gets one behaviour, and
the same merchant PUTting the same partial object gets another.

The failure is invisible at the call site. Both requests succeed, both return 200, and the
difference only shows up as fields that quietly emptied.

That collision was first settled by refusing PUT outright, and later reopened
([Issue #81](https://github.com/granam/ajajaj/issues/81)): the two verbs are told apart by their
media types, and PUT is off unless a deployment turns it on. Both halves follow.

## Decision: PATCH via JSON Merge Patch; PUT replaces, and only where offered

**`PATCH /products/{code}` with `Content-Type: application/merge-patch+json`** (RFC 7386) is
the way to change part of a product. **`PUT /products/{code}` is RFC 9110 full replacement**,
and exists only on a deployment that sets `ajajaj.api.offers_put` (off by default).

RFC 7386 defines exactly our three states, and defines them the way we had already decided:

| Wire | Merge Patch meaning | Our rule |
|---|---|---|
| member omitted | leave the target alone | `absent` — preserve |
| `"description": null` | remove the member | `explicit clear` |
| `"description": ""` | set it to `""` | `empty` — an ordinary value |

That is the import contract, already standardised, with a registered media type and a
specification to point clients at. Inventing a convention that means the same thing would be
strictly worse: the same semantics with none of the recognisability, and a client library that
already speaks merge-patch would have to be told not to.

### PUT: true replacement, off unless a deployment asks for it

**Where it is offered, PUT stores what `POST` would create from the same body, at this code.**
An omitted `description` is cleared, an omitted locale is removed, an omitted `currency` is the
shop's and an omitted `available` is `true`. What a new product cannot do without (`price`, the
shop locale's translation, a name and slug per locale) is refused with `422`, never written as
nothing. A `code` in the body must be the one in the path: replacement reads the body as the
resource, so a different code would read as a request to move it, which PATCH refuses too. A
code no product carries is `404`; PUT does not create. A locale sent as `null` is refused: in a
whole product a locale is listed or left out, and `null` is merge-patch's spelling of a removal.

**The media type is what tells a client which verb it holds.** PATCH accepts only
`application/merge-patch+json` and answers `415` to anything else; PUT accepts the plain JSON
types and answers `415` to a merge patch. A client cannot send one believing it is the other
without its request being refused, which is the signal the first version of this document
said HTTP lacked.

**Off by default, globally.** `ajajaj.api.offers_put` is one switch for the whole API, never
per resource: a PUT that replaces on one resource and answers `405` on another is the
inconsistency the switch exists to avoid. It is a compile-time parameter rather than an env
variable, because routes and API metadata are built from it.

**Off means absent, not hidden.** `OptInPutResourceMetadataCollectionFactory` removes every
operation whose method is `PUT` from API Platform's metadata, however it was declared, and that
metadata is what both the routes and the OpenAPI document are built from, so the verb vanishes from both together. Hiding only the
documentation would leave a destructive verb live on a deployment that never opted in.
With PUT absent, Symfony's router answers `405` with `Allow: GET, PATCH`, built from the
routes that exist.

#### Why the flat refusal did not survive

It rested on one argument: PUT and PATCH would disagree about omission, and nothing at the
HTTP layer would make a client notice which semantics it was getting. Both halves were weak.

**The confusion it guarded against does not happen in this ecosystem.** Every core in
`reference/` was read for it, mostly in its routing and update handlers; where a row rests on
something else, the row says what:

| core | PUT routed? | PATCH? | PUT semantics |
|---|---|---|---|
| Sylius | yes | no | **partial merge**: `standard_put: false` in `ApiBundle/Resources/config/app/config.yaml`, a deliberate opt-out of API Platform's RFC behaviour |
| WooCommerce | yes, via `WP_REST_Server::EDITABLE` (a WordPress core constant, `POST, PUT, PATCH`; WordPress is not in `reference/`) | yes, same callback | **partial merge**: every field `isset`-guarded in `prepare_object_for_database()` |
| Spree | yes, Rails alias | yes, same `update` action | **partial merge**: its API spec (`spree/api/spec/integration/spree/api/v3/admin/products_spec.rb`) says "Updates a product. Only provided fields are updated." |
| Shopware | **no**: `405 Allow: GET, PATCH, DELETE` | yes | n/a |
| Medusa | **no**: update is POST | no | n/a |
| Vendure, Saleor | GraphQL only | n/a | n/a (`patchEntity`: absent preserved, explicit null clears) |
| Broadleaf, Shopizer | **no**: no PUT or PATCH mapping in the cloned sources | no | n/a |
| bitbag-elasticsearch | read only | n/a | n/a |

Nobody implements full replacement. The three that route PUT all merge, and two of them route
it only incidentally (`EDITABLE` is literally `POST, PUT, PATCH` to one callback; Rails
`resources` sends PUT and PATCH to the same action). So no client expects PUT to clear what it
leaves out, and that is exactly why replacement must be opt-in: offered unasked, honest PUT
would surprise every integrator who learnt the verb elsewhere.

**And the claim about the HTTP layer was untrue of this API**, since the media types above
already told the verbs apart. The real worry was client carelessness, which the `415` on both
sides answers.

The earlier text also said the `405` carried `Allow: GET, PATCH, DELETE`. It never did: Symfony
builds the header from the routes that exist, and DELETE is deliberately not built (below).

### Why not JSON Patch (RFC 6902)

The op-array alternative — `[{"op": "remove", "path": "/description"}]` — is more expressive and
would pair neatly with the `given.pointer` member the error contract already reserves, since its
`path` *is* a JSON Pointer.

Refused on cost to clients, which is the whole audience. Merge Patch's body is the resource, so
a client sends a subset of what it received; JSON Patch's body is a program against the
resource, so a client must build op arrays and reason about `add` versus `replace` for a member
that may or may not exist. For a catalogue whose writes are "change this price", "clear this
description", that is a permanent tax for expressiveness nobody asked for.

The `given.pointer` pairing survives anyway, and is the next section.

**What Merge Patch cannot express, stated plainly**, because the RFC's own limitation is real:
a `null` always means removal, so a member whose *value* is legitimately `null` cannot be set
through merge-patch. No field on `ProductResource` has that shape — a null description means
"no description", which removal expresses exactly — so the limitation costs nothing today. If a
field ever genuinely needs a null value distinct from absence, that field gets JSON Patch on a
sub-resource, not a second whole-API convention.

## Validation failures address the body by JSON Pointer

`given.pointer` was documented and unproduced. It is now what a body failure carries:

```json
{
  "type": "/errors/request-has-several-problems",
  "title": "Request has several problems",
  "status": 422,
  "detail": "2 problems with this request.",
  "metadata": {},
  "errors": [
    {
      "type": "/errors/request-field-invalid",
      "title": "Request field invalid",
      "status": 422,
      "detail": "A slug may contain only lower-case letters, digits and single hyphens.",
      "metadata": { "given": { "pointer": "/translations/cs/slug", "value": "Kolagen_XL" } }
    },
    {
      "type": "/errors/request-field-invalid",
      "title": "Request field invalid",
      "status": 422,
      "detail": "A product needs a code.",
      "metadata": { "given": { "pointer": "/code", "value": "" } }
    }
  ]
}
```

Three things this pins, each of which was a choice:

**`pointer`, not `parameter`.** The location key names its kind, which is what
`ProblemMetadata` was built for. A client that already reads `given.parameter` from a query
failure does not have to guess whether a body failure reuses the name for something else, and
one addressing scheme never has to be inferred from another.

**A validator violation's property path is translated into a JSON Pointer, not published
raw.** Symfony writes `translations[cs].slug`; RFC 6901 writes `/translations/cs/slug`. Those
are different languages for the same address, and publishing the framework's dialect would make
the wire format a fact about our dependency. `ViolationPointer` does the conversion in one
place, so no producer can invent a second spelling — the same reasoning that made
`ProblemMetadata::forParameter()` a factory rather than an array literal.

**422, not 400.** A syntactically valid JSON body whose *content* breaks a rule is what 422
means (RFC 9110 §15.5.21, via WebDAV). 400 stays for a body that is not JSON at all, or a
`Content-Type` this endpoint does not accept — the client's remedy differs, so the status does.

**Several failing fields are several problems**, in the `errors` array, exactly as several bad
query parameters already are. This is the workload that member was designed for and had never
carried; the singular `given`/`expected` pair needed no change to fit it, which was the point of
settling that shape against the plural case.

## Silence is the failure mode, and it is what a write must never answer

Four ways this endpoint could answer 200 or 201 without doing what was asked, all found by
probing the running API rather than by reading the code. Recorded because they are the same
mistake in four costumes, and the next write endpoint will be able to make it too.

**A member of the wrong shape names nothing, so applying it does nothing.**
`{"translations": null}` and `{"translations": {"cs": "a string"}}` both parsed, both named no
locale, and both reported success having changed nothing — a client removing every translation
was told it worked. The shape is now refused at both levels. The general rule: when a loop over
a client's input can legitimately run zero times, ask separately whether the input *could* have
named anything, because "you asked for nothing" and "what you sent could not be read" are
different answers and only one is honest.

**A locale key that looks like a number crashed one path and worked on the other.** PHP
coerces `'1'` to `int` when it becomes an array key, so the create path — which carries
translations through an array before applying them — handed an integer to a `string` parameter
and threw, while the patch path never used a key and answered 200. Both now refuse a locale
that is not shaped like a BCP 47 tag, which removes the class rather than the symptom: a tag
starts with a letter and so can never be coerced. Whether the locale *exists* is still the
translation resolver's question, answered against the `Locale` table.

**`{}` is a valid patch and was refused.** `json_decode` returns the same empty PHP array for
`{}` and `[]`, so a list check rejected an empty object as a JSON array. A client generating a
patch from a diff sends `{}` whenever the diff is empty, so this refused the most ordinary
request there is. `$decoded === []` has to be allowed explicitly wherever that idiom appears.

**Validating in two passes reports one field per round trip.** `create()` threw after reading
price and currency, then read translations and threw again — so a body wrong in both halves
disclosed only the first, and the client heard about the second only after fixing the first and
retrying. That is precisely what collecting problems exists to prevent, and `apply()` had it
right. Everything readable is now read before anything is thrown.

**And that ordering has a second reason, which is why it is not merely tidier.** The code
generator draws from a PostgreSQL sequence, and `nextval` is deliberately never rolled back —
that is what makes it safe under concurrency. So a create that built the product before
validating burnt a code on every refused attempt, and a client retrying a 422 left permanent
gaps in the generated series. Validate, then construct.

**Neither path may leave a product without the shop's own locale**, and the two halves were
found a review apart — which is the lesson worth keeping: guarding `create()` looked like the
fix, and the same wound was open on `PATCH` from the other direction. Removing the default
locale's translation was in fact the worse of the two, because the listing renders every
product, so one such row 500'd the whole collection endpoint rather than just its own page.

**A create without the shop's own locale persisted a product nothing could read.** The read
path walks requested → parent → default and treats "none answered" as unrecoverable, so a
product created with only a Polish translation returned 500 while rendering the very response
confirming it — and every later `GET` of that product returned 500 too, with no way to repair
it through this API, since it could not be fetched to be patched. A translation in the default
locale is now required, refused before anything is stored.

**And the shape check was not the whole answer for locales.** A well-formed but long tag —
`zh-cmn-Hans-CN` is a real one — passed the regex and reached PostgreSQL, which answered
`SQLSTATE[22001]`. The column was sized and never constrained, so the length was enforced only
by the driver. The constraint now sits on the entity beside the column, which is where every
write path picks it up, the import included.

**A negative price was accepted, and only this branch made that reachable.** `Money`
validates its currency and deliberately not its amount — a later refund or adjustment is a
signed amount over the same value object — so nothing downstream refused one, and until there
was a write endpoint nothing could supply one either. The bound therefore belongs where the
*meaning* is known rather than on the value object: a price cannot be negative, and zero is
allowed, because a giveaway is priced at nothing and that is a price.

**A duplicate slug was a 500, because the constraint lived only in the database.** Two
products cannot share an address, and the `uniq_product_translation_locale_slug` index said so — but nothing said it in
PHP, so a collision came back as `SQLSTATE[23505]`. `Product::$code` and `ProductVariant::$sku`
had carried `UniqueEntity` for exactly this reason since before there was a write endpoint;
the translation's two indexes had not. They do now, with `errorPath` pointing the violation at
the member the client sent, so the answer is `/translations/cs/slug` rather than a complaint
about the object as a whole.

The pattern is worth naming, since it is the third variation of it on this branch: **a rule
enforced only by PostgreSQL is a 500 waiting for its first client.** Every constraint the
database holds needs a PHP counterpart before a request can reach it.

That one is now enforced rather than remembered. `ProductValidationTest` reads each entity's
unique indexes out of the Doctrine mapping and fails if any lacks a matching `UniqueEntity`,
so an index added tomorrow is caught here rather than by whoever first collides with it. The
generated primary key is the single exemption, because nothing supplies it and no request can
collide with one.

**A number too large to be a float crashed the error body itself.** `1e400` decodes to `INF`,
which `is_scalar()` calls a scalar, so it was echoed into `given.value` and threw "Inf and NaN
cannot be JSON encoded" while rendering — a 500 raised by the very response that was correctly
refusing the request, and from *any* member rather than only a numeric one, since every
refusal publishes what the client sent. A value JSON cannot express is a value that member
cannot carry, so it is named by its type like a nested object.

Worth noting where this one came from: it is the only failure on this branch that lives in the
*error* path rather than the write path, which is why probing found it and no test shaped
around valid-ish input would have.

## Which resources get writes, and in what order

**Product first, and product only, in this change.** The rest is recorded here so the asymmetry
is explicit before someone writes the obvious wrong thing.

| Resource | Verb | Why |
|---|---|---|
| Product | `POST /products`, `PATCH /products/{code}` | The atom. `ProductFactory` already generates a code when none is supplied |
| Product | `PUT /products/{code}` | Full replacement, only where `ajajaj.api.offers_put` is set — see above |
| Product | `DELETE /products/{code}` | Deliberately **not** built — see below |
| Variant price | `PATCH /variants/{sku}` | Price lives on the variant, never the product (`docs/core-code-study.md`) |
| Variant stock | **`POST /variants/{sku}/stock-entries`** | Stock is an append-only ledger, not a mutable quantity |

**`PATCH /variants/{sku}` must never carry a `stock` field**, and that is the asymmetry worth
stating loudest. Stock is a ledger (`docs/priorities.md`), so "set stock to 5" is not an update
of a number — it is a POST of an entry that happens to bring the running total to 5. A PATCH
field would make the ledger's whole guarantee optional: a warehouse adjustment and an
order-driven change stop travelling the same path the moment one of them can write a column.

Nothing prevents that today except this paragraph, because no variant endpoint exists yet.
When one is written, the absence of a `stock` member is a contract, not an oversight.

**DELETE is refused in favour of a status change**, and no DELETE route exists. For a catalogue,
removing a product that appears in past orders is usually wrong, and every core surveyed that
allows it has an entity graph that outlives the deletion anyway. What a merchant means by
"delete" is "stop selling this and stop showing it", which is a visibility flag — and that flag
does not exist yet, so it is honest to offer neither rather than to offer the destructive half.

## Idempotency: designed in, and now implemented

**`POST /products` honours `Idempotency-Key`.** A repeat carrying the same key is answered
with the first attempt's stored response — its status and its body — instead of creating a
second product.

The section previously said the header was accepted and ignored, which was the honest
description of a reservation: publishing it as functional before it stored anything would
have been a promise the shop could not keep. Kept as a heading rather than deleted, because
"a client may send this and it does nothing" is worth being able to find in the history of a
file that once said it — and because the additive claim made there is what this change cashes
in. A client written against the reserved header needs no change to get replay protection.

### Three things a repeat can be, and only one is a replay

| Second request | Answer | Why |
|---|---|---|
| same key, same request, first still running | `423 Locked` | nothing is stored yet |
| same key, same request, first finished | the stored response | the case the header exists for |
| same key, *different* request | `409 Conflict` | a client bug, and refusing is the honest answer |

**The in-flight case is a race, not a repeat, and it is the one a naive implementation
misses.** A store that remembered only *finished* requests would let two simultaneous
identical requests both through, and both would create — the precise failure the header is
sent to prevent. So the reservation is `SET NX`: one atomic step that both claims the key and
reports what already holds it, rather than a read followed by a write with a window between
them. `423` rather than `409` because the two tell a client different things — a lock is about
the moment and invites the same request again shortly, while a conflict is about the request
and says retrying it unchanged is pointless.

**Reusing a key on a different request is refused rather than served.** Replaying the first
response would look like success while ignoring what was asked: the client would read a `201`
naming a product it never sent and record it as the one it did. Creating anyway would make the
key mean nothing, which is what the client sent it to avoid. The offending body is not echoed
back — what the *first* request contained is by definition not what this client sent, and
publishing it would hand whoever reused a key a copy of somebody else's request.

**A `4xx` is stored and replayed; a `5xx` is not.** A request refused on its merits will be
refused the same way again, so replaying the refusal is honest and cheaper than re-validating
it. A `5xx` is the server's fault and a retry should genuinely retry — storing one would make
a transient failure permanent for the whole retention window, which is the opposite of what
the client asked for by sending the header.

### What a key is, and how long it lives

**Keys are remembered for 24 hours**, matching Stripe's window, which is the one clients are
most likely to have been written against. The number is configuration
(`AJAJAJ_IDEMPOTENCY_RETENTION_SECONDS`) but it is also *published*, because a retry policy
cannot be designed without it: a retry beyond the window is a first attempt, and creates.

**An unanswered reservation expires far sooner — five minutes — and that gap is deliberate.**
A request that dies without reaching `kernel.response` (a fatal, an OOM kill, a recycled
worker, a client disconnect) never releases its key; with the full window on the reservation
every retry would answer `423` for a day, which is the lockout releasing exists to prevent,
reached by the one route that skips it. A reservation only has to outlive an in-flight
request.

**A key is at most 255 printable ASCII characters**, Stripe's cap. Over-long or unprintable
is a `400` rather than a truncation, because shortening merges two keys a client meant to
keep apart — and then answers its second request as a duplicate of its first.

**If the store cannot be reached, a request *carrying a key* is refused with `503` and every
other request is unaffected.** The refusal is the opposite of what a cache would do: a cache
that is down is skipped, because its absence costs only time, while this store is the thing
that stops a retry creating a second product — proceeding without it would drop the guarantee
the client asked for, silently, exactly when the infrastructure is unhealthy and retries are
most likely.

The *other* half is the one that had to be built rather than reasoned about. The connection
is opened by the first call that needs it, so a `POST` with no key never touches Valkey; when
it was injected open instead, an unreachable Valkey made every write 500 with the connection
string in `detail` — an optional feature taking the whole write API down with it. Found by
stopping the container and sending both requests, not by a test.

**Valkey, not a table**, because this is a store with an expiry rather than a column. A table
needs a sweeper, and a sweeper nobody runs turns the retention window into "forever" — so a key
reused a year later would replay a response about a product that no longer exists.

**That is a default, not a commitment.** `IdempotencyStore` is the seam, and swapping it is the
same one-line change as repointing `ProductSource` at OpenSearch or `EntityIdGenerator` at
another engine: repoint the alias in `config/services.yaml`. The listener type-hints the
interface, nothing in `src/` names the Valkey class, and `IdempotencyStoreUnavailable` belongs
to the interface rather than to Redis — so a replacement inherits the published `503` without
writing one. The store's own settings live in `config/packages/idempotency_valkey.yaml`, apart
from the feature's, so replacing it is a matter of not loading that file rather than of editing
around a datasource no longer in use.

Four methods, all primitive-typed: `reserve`, `complete`, `release`, `forget`. The one
requirement not visible in the signatures is stated on `reserve()` — **a reservation must expire
far sooner than a stored answer**, or a request that dies without releasing its key locks out
every retry for the whole retention window.

**Completing and releasing are compare-and-swap, not blind writes.** A reservation expires and
Valkey evicts under memory pressure, so a stalled request can finish long after another has
claimed the same key and answered. Writing unconditionally would replace that newer answer
with the older one — and the second client's retry would be replayed a response naming a
product it never created — while deleting unconditionally would remove a valid answer and let
a third create happen. Both are guarded by the fingerprint, compared inside Valkey by a Lua
script, which is the only form that is atomic and one round trip.

**What identifies a repeat includes the media type.** This API makes `Content-Type` carry
meaning — `application/merge-patch+json` says an omitted member is preserved — so identical
bytes under two types are two requests, and one must never replay the other's answer.

**What identifies a repeat is method, path and body**, hashed. The *credential* is deliberately
not part of it: a key is claimed after authorization, so two accounts cannot race for one key
without one of them already being refused, and folding the token in would make a client that
rotated its credential mid-retry create a second product.

### Where it lives, and why not in the processor

**A `kernel.request` listener, not `ProductWriteProcessor`.** Replay protection is identical
for every write endpoint, so the next one inherits it without its author knowing the class
exists — the same argument that put content negotiation and authorization in listeners. A
per-processor implementation is one somebody eventually writes differently, and two endpoints
deduplicating by different rules is worse than one that does not deduplicate at all.

**It runs below the firewall and below authorization**, and that ordering is load-bearing
rather than tidy. A key claimed before authentication would let an anonymous caller lock an
arbitrary key for the whole retention window, and its rightful holder would answer `423` until
it expired — a denial of service costing one request. So a `401`, `403` or `406` leaves the key
untouched, and the corrected request is a first attempt rather than a replay of its own
refusal.

Like `PermissionListener`, it carries a hand-written priority rather than a relative anchor, and
for the same structural reason: `OrderedListenerPass` emits one contiguous block per event
bounded by the tightest anchor any member names, so anchoring this below the firewall would drag
`ContentNegotiationListener` down with it — a listener whose own constraint is `after: router`
and whose whole point is answering first.

**Which operations take a key is declared, not inferred from the method.** `POST` is the case
today, but "is this a POST" is nearly the right question rather than the right one: merge-patch
is idempotent by construction, so `PATCH` needs no key *until* one computes a value from the
current one — a `+10%` over a price list would — and that operation should declare itself rather
than make the mechanism grow an opinion about which patches are safe. An operation that declares
nothing ignores the header, so no endpoint starts refusing requests because a client sent one.

**A replay draws no code from the sequence**, which is the constraint this had to satisfy from
the other side. `nextval` is never rolled back — that is what makes it safe under concurrency,
and it is why a create that built the product before validating burnt a code on every refused
attempt. Answering from the store short-circuits the kernel, so nothing downstream runs at all;
a `423`-refused concurrent attempt draws none either.

**`Idempotent-Replay: true` marks a replayed response.** Not a contract — a client must behave
identically either way, which is the point — but it is what lets an operator tell a duplicate
submission from a genuine one while reading logs.

## Auth: these endpoints now require a permission

**Closed.** Every write endpoint, PUT included where offered, requires `catalogue.product:write`;
the reads stayed public.
The model is `docs/auth.md` and what enforces it is described in
[implementation/authorization.md](implementation/authorization.md) under
"Authorization: an endpoint names a permission, and the answer is a row".

This section previously recorded the gap — the endpoints shipped open, which was correct while
the API was read-only and stopped being correct here. Kept as a heading rather than deleted,
because the sentence "these endpoints are open" is worth being able to find in the history of
a file that once said it.

## What is not decided here

**Bulk mutation.** `docs/priorities.md` argues it is a core seam rather than admin polish, and
that bulk operations must travel the same event path as single ones. That is true and it is not
this endpoint: a bulk contract needs the match-key modes (`update-only` / `upsert` /
`create-only`) and the dry-run diff that document specifies, which is a design of its own. What
this change owes it is that nothing here forecloses it — merge-patch semantics per item are
exactly what a bulk PATCH would apply per row, so the omission rule is already the same in both.

**The admin UI.** Out of scope by the issue's own statement.
