<?php

declare(strict_types=1);

namespace Ajajaj\Api\QueryParameter;

/**
 * Names the query parameters a module adds to an operation.
 *
 * The seam that stops the accepted set being a core constant. A provider's list was complete
 * by construction only for as long as nothing outside `Ajajaj\Catalogue` could want a
 * parameter — and the pipeline exists to make that false. A Resolve-stage hook narrowing the
 * catalogue for a customer group is the documented use case, and the moment it wants
 * `?customerGroup=wholesale` it meets an allow-list it cannot reach from outside the module
 * that owns it.
 *
 * The accepted set is therefore the union of declarations. Additive, so a module adding one
 * breaks nothing, and closed, so a name nobody declared is still refused — the property that
 * made refusing unknown names worth doing. A wildcard prefix would have been the easy
 * version and was refused in CLAUDE.md: an API that accepts input it cannot describe has
 * stopped being able to publish its own contract.
 *
 * One declaration, three effects — the name enters the accepted set, the published OpenAPI
 * operation, and what its module may read back. Nothing can read a parameter it did not
 * declare, and nothing can be accepted without appearing in `/openapi`.
 *
 * Implementing the interface is the whole registration; `_instanceof` in services.yaml tags
 * it. A declaration that had to be tagged by hand would eventually be written without the
 * tag, and the symptom — a parameter refused as unknown by the endpoint that documents it —
 * would send its author looking at the endpoint rather than at the missing tag.
 */
interface DeclaresQueryParameters
{
    /**
     * @return list<QueryParameter>
     */
    public function queryParameters(): array;
}
