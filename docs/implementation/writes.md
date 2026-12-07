# Writes

Moved out of [CLAUDE.md](../../CLAUDE.md), which keeps the short form of these rules.
**Read this before changing a write operation or request body handling.**

## Writes: merge-patch, and PUT only where offered

**`POST /products` creates, `PATCH /products/{code}` changes, and `PUT /products/{code}`
replaces where a deployment offers it.** The reasoning is [docs/write-api.md](../write-api.md);
what follows is what bites while writing code.

**PATCH is JSON Merge Patch (RFC 7386), sent as `application/merge-patch+json`.** Its three
states are the ones `docs/priorities.md` had already committed to for imports — an omitted
member preserves, `null` clears, `""` is an ordinary value — so the standard was adopted
rather than a convention invented that would mean the same thing with none of the
recognisability.

**PUT is off unless `ajajaj.api.offers_put` is set** (`config/packages/put.yaml`), and then
it is full replacement: the product becomes what `create()` would build from the same body,
at its existing code. Like PATCH it writes the default variant only, since variants are not in
the write shape yet; any other variant is left as it is. Things that bite:

- **Off means removed from the metadata, not hidden.** `OptInPutResourceMetadataCollectionFactory`
  wraps API Platform's metadata cache, which every source of operations API Platform ships sits
  inside (attributes, the YAML, XML and PHP extractors, mutators; checked against its DI config),
  and removes any operation whose method is `PUT`, whatever its letter case, so the route and the
  OpenAPI entry vanish together. Decorating the attribute reader instead would let a PUT declared
  any other way through, and a decorator a shop adds outside the cache can still add one. The
  `405` is then Symfony's router answering for a route that does not exist; nothing in `src/`
  produces it. `PutNotOfferedTest` pins that state, and
  `PutOfferingKernel` (own cache and build directories) runs the tests of the other one.
- **The processor tells writes apart by operation name**, never by whether the path carries a
  code: PATCH and PUT both do, and routing a PUT to `apply()` would merge what the client asked
  to replace.
- **Each verb refuses the other's media type with 415.** That is what lets a client notice
  which semantics it is getting, the argument the earlier flat refusal of PUT rested on.
- **The PUT route is not in `CatalogueApiVersions`:** it exists only where PUT is offered, and
  a declaration naming no route fails the cache warmup.
- **Replacement never draws from the code sequence**, because it never calls the factory, and
  it shares `create()`'s reading so a required member cannot be required on one and not the
  other.

DELETE is absent for a different reason: what a merchant means by it is a visibility flag,
which does not exist yet, so neither half is offered.

**`deserialize: false` on every write operation, and it is load-bearing.** API Platform would
decode the body into `ProductResource`, whose properties are typed and non-nullable — so
`absent` and `null` become one value before any code runs and the whole contract dies at the
framework boundary, invisibly, with every field still looking right. `MergePatchDocument`
holds the decoded array instead and is asked `names()` / `clears()` before `value()`.

Two consequences that are easy to miss, both found by a failing test rather than by reading:

- **`read: false` too, on PATCH.** API Platform's `ReadProvider` otherwise runs first and
  404s before the processor is reached, because the operation declares no provider — and it
  cannot: applying a patch needs the *entity*, while a provider yields the read DTO, which
  has no setters and is not what gets persisted.
- **The 415 moved with the body.** `DeserializeListener` is where API Platform raises it, and
  `deserialize: false` skips that listener — so plain JSON was accepted on PATCH, which is
  exactly the ambiguity between PATCH and PUT that the media types exist to prevent.
  `JsonMergePatchReader` now takes the accepted media types per operation and refuses the rest.

**`{}` and `[]` decode to the same empty PHP array**, so every "is this a JSON object?"
check has to allow `$decoded === []` explicitly or it refuses an empty patch — which is what
a client sends whenever the diff it generated was empty. The idiom appears three times, in
`JsonMergePatchReader` and twice in `ProductWrite`; it is stated at each rather than
extracted, because the reason differs slightly per site and a shared helper would hide which
one is being asked.

**A numeric-looking string stops being a string once it is an array key.** PHP coerces
`'1'` to `int` there, so carrying a client-supplied key through an array turned a locale into
an integer and `Product::translate(string $locale, …)` threw a TypeError under `strict_types`
— a 500 for a request that deserved a 422, and only on the path that used an array key, so
the create endpoint crashed where the patch endpoint answered 200. The fix is to validate the
*shape* of such a key before it is used as one; a BCP 47 tag starts with a letter, so
requiring that removes the whole class rather than the symptom. Worth remembering wherever a
key comes from JSON: `array_map(strval(...), array_keys(...))` does not survive a round trip
back into an array.

**A write must never answer success for something it did not do.** Four bugs of that shape
were found by probing the running endpoint rather than by reading the code, and they are the
same mistake in four costumes — see [docs/write-api.md](../write-api.md). The rule they
yield: when a loop over client input can legitimately run zero times, ask separately whether
the input *could* have named anything, because "you asked for nothing" and "what you sent
could not be read" are different answers and only one of them is honest.

**`validate: false` as well, and not because validation is unwanted.** API Platform's
`ValidateListener` publishes a `ConstraintViolationList` body, which is not RFC 9457 and does
not match the published Problem schema. The writer validates the **entity** — where the
constraints already live, next to the columns they describe — and renders violations as
`errors` with `given.pointer`, so this API has one error shape rather than two.

**Validation failures are 422 and address the body by JSON Pointer.** `translations[cs].slug`
becomes `/translations/cs/slug` through `ViolationPointer`, in one place, so a member never
gets two spellings. 400 stays for a body that could not be *read* — absent, not JSON, or JSON
that is not an object — because the client's remedy differs. Several failing fields are
several problems in `errors`; one failure stays one problem, the same rule
`criteriaFrom()` applies to query parameters.

**The OpenAPI problem decorator covers every method, not just GET.** It was GET-only for as
long as the API was read-only, and a write operation inherits API Platform's stock `Error`
and `ConstraintViolation` schemas unless something replaces them — so `POST /products`
published a 422 shaped like a ConstraintViolationList while returning a problem. Nothing
failed; the documentation was simply wrong, which is worse than missing, because a generated
client trusts it. `ApiMatchesDocumentationTest` now validates real write responses too.

**What a write may not do**, each refused rather than ignored so a client is never told 200
for something that did not happen: change `code` (it is the address the resource answers at),
send `currency` without `price` (it would reinterpret the existing amount in another
currency), or name a member the resource does not have.

**When variants get their own endpoint, `PATCH /variants/{sku}` must carry no `stock`
member.** Stock is a ledger, so "set stock to 5" is a POST of an entry, not an update of a
number — and a PATCH field would let a warehouse adjustment and an order-driven change travel
different paths, which is the corruption the ledger exists to prevent. Nothing enforces this
yet except the note here and in the document.

**Auth: these endpoints require `catalogue.product:write`.** See [authorization.md](authorization.md).
Reads stayed public, deliberately.
