# Query parameters

Every query parameter an endpoint accepts. A name not listed for an endpoint is refused with
[`/errors/query-parameter-unknown`](problem-types.md), never ignored, and a name ending in `[]`
takes a list: `?availability[]=in_stock&availability[]=on_backorder`.

What each one does, the values it takes and its default are published in the running
application's `/openapi.json`, generated from the same declarations this list is checked against.

| Endpoint | Parameter |
|---|---|
| `/products` | `limit` |
| `/products` | `after` |
| `/products` | `sort` |
| `/products` | `direction` |
| `/products` | `countMode` |
| `/products` | `currency` |
| `/products` | `availability[]` |
| `/products` | `priceMin` |
| `/products` | `priceMax` |
| `/products/{code}` | `currency` |

A plugin can add parameters of its own to an endpoint; they are refused or accepted, and
published, exactly like these.
