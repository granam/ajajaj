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
     * @param non-empty-string     $name       without the `[]` suffix a multi-value parameter
     *                                         carries on the wire, which `wireName()` appends.
     *                                         Case-sensitive per RFC 3986, so a casing slip is
     *                                         a different parameter rather than a near-miss
     * @param array<string, mixed> $schema     JSON Schema, published as the parameter's
     *                                         `schema`. For a multi-value parameter this is the
     *                                         schema of one *item*; `wireSchema()` wraps it in
     *                                         the array, so a declaration cannot describe a
     *                                         list while accepting a scalar
     * @param bool                 $multiValue whether this parameter takes several values. The
     *                                         whole difference between `foo` and `foo[]`, in
     *                                         one place, so the accepted name, the published
     *                                         schema and the runtime check cannot disagree
     */
    public function __construct(
        public string $name,
        public OperationName $operation,
        public string $description,
        public array $schema,
        public bool $multiValue = false,
    ) {}

    /**
     * The name as it appears in the query string.
     *
     * `[]` is a suffix on the *name*, not a syntax the value carries — PHP parses
     * `availability[]=in_stock` into the key `availability`, so a client sends one spelling
     * and this API refuses the other. Derived rather than declared, because a parameter
     * named `foo[]` whose `multiValue` said false would accept a scalar under a name
     * promising a list.
     *
     * @return non-empty-string
     */
    public function wireName(): string
    {
        return $this->multiValue ? $this->name . '[]' : $this->name;
    }

    /**
     * The schema as published, which for a multi-value parameter is an array of the declared
     * item schema.
     *
     * Wrapping here rather than in the declaration is what keeps `?availability[]=nonsense`
     * refused by the same enum the documentation shows: one list of cases, wrapped for
     * publication, never restated.
     *
     * @return array<string, mixed>
     */
    public function wireSchema(): array
    {
        if (!$this->multiValue) {
            return $this->schema;
        }

        return ['type' => 'array', 'items' => $this->schema];
    }
}
