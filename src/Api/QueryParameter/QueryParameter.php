<?php

declare(strict_types=1);

namespace Ajajaj\Api\QueryParameter;

/**
 * One query parameter, on one operation, as both an accepted name and a published one.
 *
 * The single fact behind three effects: the name enters the operation's accepted set, its
 * OpenAPI parameter list, and what the declaring module may read back. Those were three
 * hand-kept copies — `ACCEPTED_PARAMETERS` and the `parameters:` list inside `#[ApiResource]`
 * agreed only because one person edited both each time. Adding to one and not the other
 * fails in opposite directions: a parameter refused before it can be read, or one accepted
 * and undocumented.
 *
 * The schema is OpenAPI's verbatim rather than a vocabulary of our own, because it is
 * published unaltered — anything else would mean translating it back at the boundary and
 * limiting what a declaration can say to what the translation happens to cover.
 */
final readonly class QueryParameter
{
    /**
     * @param non-empty-string     $name   as it appears in the query string, case-sensitive
     *                                     per RFC 3986 — so a casing slip is a different
     *                                     parameter, not a near-miss
     * @param array<string, mixed> $schema JSON Schema, published as the parameter's `schema`
     */
    public function __construct(
        public string $name,
        public OperationName $operation,
        public string $description,
        public array $schema,
    ) {}
}
