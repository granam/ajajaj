<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\QueryParameter;

use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameterRegistry;
use Ajajaj\Catalogue\Api\Exception\NonScalarQueryParameter;

final readonly class RegistryScalarQueryParameters implements ScalarQueryParameters
{
    public function __construct(
        private QueryParameterRegistry $queryParameters,
    ) {}

    public function refuseArrayValues(array $query, OperationName $operation): array
    {
        $allowed = $this->queryParameters->acceptedNames($operation);
        $problems = [];

        foreach ($query as $name => $value) {
            // Cast because PHP turns a numeric-string query key into an int — `?1[]=x` would
            // otherwise be compared as an int against the string names the registry holds,
            // and match nothing.
            $name = (string) $name;

            // `is_array` rather than `!is_scalar`: those are the same set today, since a
            // query string can only ever produce strings and arrays of them, and naming the
            // one shape that actually arrives says what this refuses. A null would be a
            // different problem with a different remedy, and is not one this can receive.
            if (!\is_array($value)) {
                continue;
            }

            if (!$this->queryParameters->accepts($operation, $name)) {
                continue;
            }

            $problems[] = new NonScalarQueryParameter($name, $allowed);
        }

        return $problems;
    }
}
