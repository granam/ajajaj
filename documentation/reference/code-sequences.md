# Code sequences

A record created without a code gets the next number from a database sequence, zero-padded to six
digits: `000042`. Each sequence is named by a prefix.

| Prefix | Draws codes for |
|---|---|
| `product` | a product created without a `code` |

A code is drawn when the record is created, so a failed or abandoned creation leaves a gap in the
numbers. A repeated `POST` carrying the same `Idempotency-Key` gets the stored answer and draws no
new code.
