# Problem types

Every error this API returns is an [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457) problem
document. Branch on its `type`, which is the contract and the same in every environment; `detail`
is prose for a person and may change. What the request did wrong is in `metadata.given`, and what
would have been accepted is in `metadata.expected`.

The status, title and the shape of `metadata` for each type are published in the running
application's `/openapi.json`, generated from the same declarations this list is checked against.

## Declared types

| Type | What to do |
|---|---|
| `/errors/api-format-not-supported` | Ask in `Accept` for a media type this API serves, listed in `metadata.expected.allowed` when it is known. |
| `/errors/api-version-not-available` | Ask in `Accept` for one of the versioned media types in `metadata.expected.allowed`: this endpoint cannot produce the version asked for, though other endpoints may. |
| `/errors/api-version-not-supported` | Ask in `Accept` for one of the versioned media types in `metadata.expected.allowed`. |
| `/errors/authentication-required` | Send a valid access token as `Authorization: Bearer …`; get one, or a fresh one, from `POST /auth/token` or `POST /auth/token/refresh`. |
| `/errors/credentials-rejected` | Log in again with the e-mail and password: the credentials sent to `/auth/token` were refused, or the refresh token is no longer usable. |
| `/errors/currency-not-priced` | Ask in a currency the shop prices in. |
| `/errors/cursor-unreadable` | Start the listing again from its first page; a cursor is opaque. |
| `/errors/filter-field-unknown` | Nothing on the client side: server code filtered on a field that does not exist. Report it. |
| `/errors/idempotency-key-reused` | Use a new `Idempotency-Key`: this one belongs to a different request. |
| `/errors/idempotency-key-unusable` | Send a key of at most 255 printable ASCII characters. |
| `/errors/idempotency-store-unavailable` | Retry later. A request without `Idempotency-Key` is not affected. |
| `/errors/permission-denied` | The token is valid but its holder lacks the permission in `metadata.expected.permission`. |
| `/errors/product-not-found` | Check the product code in the path. |
| `/errors/query-parameter-has-wrong-shape` | Send the parameter under the spelling the endpoint accepts: `name[]` for a list, `name` for one value. |
| `/errors/query-parameter-invalid` | Send a value that satisfies `metadata.expected`. |
| `/errors/query-parameter-repeated` | Send the parameter once. |
| `/errors/query-parameter-unknown` | Use one of the names in `metadata.expected.allowed`. |
| `/errors/rate-limit-exceeded` | Wait the seconds in `Retry-After`, then retry; nothing was carried out. The budget is in `metadata.limit`. |
| `/errors/request-already-in-flight` | Wait, then repeat with the same `Idempotency-Key` to get the stored answer. |
| `/errors/request-body-unreadable` | Send a valid JSON body. |
| `/errors/request-field-invalid` | Fix the member `metadata.given.pointer` points at. |
| `/errors/request-has-several-problems` | Read `errors`: each entry is one of the problems above. |
| `/errors/request-media-type-not-supported` | Send the body under a `Content-Type` from `metadata.expected.allowed`. |
| `/errors/sort-field-unknown` | Sort by a field in `metadata.expected.allowed`. |

## Types made from a status

A failure that no module declares a type for gets one made from its HTTP status, such as
`/errors/not-found` for a path no route serves, `/errors/method-not-allowed` for a method an
endpoint does not take (`DELETE` on a product, for one, and `PUT` unless the shop offers it) and
`/errors/internal-server-error`. These follow the status text, so branch on `status` for them
rather than on the type.
