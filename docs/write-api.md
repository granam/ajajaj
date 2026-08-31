# The write API: verbs, omission semantics, and the shape of a body

The API was read-only until this document. `GET /products` and `GET /products/{code}` were the
only routes, and three pieces of the error contract — the `errors` array, `given.pointer`,
`MultipleProblems` — were built for writes and had never carried one.

This settles the verb question before the first write endpoint rather than after, because the
decision collides with one already taken for imports and the collision is silent.

## The collision

`docs/priorities.md` commits to three-state partial-update semantics, copied from Shoptet:
**`absent` ≠ `empty` ≠ `explicit clear`**. An omitted column preserves the value, a
present-but-empty column clears it. That was reasoned about for CSV imports, where a column is
either in the file or not.

**PUT contradicts it.** PUT is full replacement, so an omitted field means "unset it" — the
opposite of the import rule. Offering both gives one product two write paths whose omission
semantics disagree, which is precisely the silent-data-loss class that document convicts
WooCommerce of: a merchant who exports, edits one column and re-imports gets one behaviour, and
the same merchant PUTting the same partial object gets another.

The failure is invisible at the call site. Both requests succeed, both return 200, and the
difference only shows up as fields that quietly emptied.

## Decision: PATCH via JSON Merge Patch. No PUT.

**`PATCH /products/{code}` with `Content-Type: application/merge-patch+json`** (RFC 7386), and
**no PUT on any resource**.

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

**PUT is refused rather than merely unimplemented**, and a request to it answers `405` with
`Allow: GET, PATCH, DELETE`. An absent verb reads as "not built yet"; a refused one says the
API has an opinion. Whoever asks for PUT later can read this document and find the reason.

### Why not PUT with documented, deliberately different semantics

The option the issue lists, and the one that looks most accommodating: keep PUT for full
replacement, keep PATCH for partial, document that they differ.

They *do* differ, correctly, and that is the problem. The two verbs would be right in isolation
and wrong together, because nothing at the HTTP layer makes a client notice which one it is
holding. The distinction lives in prose, is load-bearing for data integrity, and fails silently
— the three properties that together define the class of bug this project keeps refusing.

An import that preserves omitted fields and a PUT that clears them cannot both be the obvious
way to "update a product". One of them will be reached for by someone who read the other's
documentation.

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
  "type": "/errors/invalid-request",
  "title": "Invalid request",
  "status": 422,
  "detail": "2 problems with this request.",
  "metadata": {},
  "errors": [
    {
      "type": "/errors/invalid-request-field",
      "title": "Invalid request field",
      "status": 422,
      "detail": "A slug may contain only lower-case letters, digits and single hyphens.",
      "metadata": { "given": { "pointer": "/translations/cs/slug", "value": "Kolagen_XL" } }
    },
    {
      "type": "/errors/invalid-request-field",
      "title": "Invalid request field",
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
products cannot share an address, and the `locale_slug` index said so — but nothing said it in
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

## Idempotency: designed in, not implemented

**`POST /products` accepts an optional `Idempotency-Key` header, and today ignores it.**

Cheap to design in and expensive to retrofit, exactly as the issue says — but "design in" here
means the header is documented as reserved and a client may send it, not that replay protection
works. Publishing it as functional before it stores anything would be a promise the shop cannot
keep, and a client retrying a create would silently get two products while believing otherwise.

Recorded so the eventual implementation is additive: a key that is stored later starts
deduplicating requests that already carry it, and a client written today needs no change.
`docs/priorities.md` names `423 Locked` as the guard for an operation already in flight — the
same header is what that will key on.

## Auth: these endpoints now require a permission

**Closed.** Both write endpoints require `catalogue.product:write`; the reads stayed public.
The model is `docs/auth.md` and what enforces it is described in `CLAUDE.md` under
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
