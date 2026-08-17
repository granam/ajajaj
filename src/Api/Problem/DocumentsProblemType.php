<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * Publishes the schema of one problem type's own metadata.
 *
 * The seam that keeps domain data out of the core envelope. `ProblemSchema` documents what
 * every problem shares — the four RFC 9457 members, plus the `given`/`expected` vocabulary —
 * and stops there; anything specific to one kind of error is documented by the module that
 * raises it, next to the exception rather than in a central list a core file would have to
 * keep in step.
 *
 * Implementations are collected by tag and published as components named `Problem<Type>`,
 * each the base Problem schema plus the members named here. A client that has branched on
 * `type` can then read exactly what that type carries; a client that has not still has the
 * open base schema, which says unknown members are expected.
 */
interface DocumentsProblemType
{
    /**
     * The slug of the type this documents, as passed to ApiProblem — 'product-not-found'.
     *
     * Returned rather than derived from the class name: the slug is the published contract
     * and a class rename must not silently repoint the documentation at a type that does not
     * exist.
     */
    public function typeSlug(): string;

    /**
     * The `metadata` members this problem type publishes, as JSON Schema properties.
     *
     * Only its own — `given` and `expected` come from the base schema and must not be
     * repeated here.
     *
     * @return array<string, mixed>
     */
    public function metadataProperties(): array;

    /**
     * Human-readable summary of when this problem is raised, for the generated documentation.
     */
    public function description(): string;
}
