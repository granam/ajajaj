<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\QueryParameter;

use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameterRegistry;
use Ajajaj\Catalogue\Api\Exception\MisshapedQueryParameter;

final readonly class RegistryParameterShapes implements ParameterShapes
{
    public function __construct(
        private QueryParameterRegistry $queryParameters,
    ) {}

    public function refuseMisshapenValues(array $query, OperationName $operation): array
    {
        $allowed = $this->queryParameters->acceptedNames($operation);
        $problems = [];

        foreach ($query as $name => $value) {
            // Cast because PHP turns a numeric-string query key into an int — `?1[]=x` would
            // otherwise be compared as an int against the string names the registry holds,
            // and match nothing.
            $name = (string) $name;

            $accepted = $this->acceptedSpellingOf($operation, $name);

            if ($accepted === null) {
                // An unknown name, which the unknown-name check reports with its own remedy.
                continue;
            }

            $sent = $this->spellingOf($name, $value);

            if ($sent !== $accepted) {
                $problems[] = new MisshapedQueryParameter($sent, $accepted, $allowed);
            }
        }

        return $problems;
    }

    /**
     * How the client spelled this parameter, as a name it would recognise.
     *
     * Derived from the request rather than written as a literal, because
     * `MisshapedQueryParameter` promises `given.parameter` is the spelling the client used —
     * a client highlighting the offending token matches it against its own query string, and
     * a hardcoded name finds nothing there. `availability[foo][]` and `availability[][]` are
     * different mistakes and must not be reported as one.
     *
     * PHP has already parsed the brackets away, so the spelling is reconstructed from the
     * shape that arrived: nesting depth becomes `[]` pairs, and a non-list array is spelled
     * with the key it actually carried.
     */
    private function spellingOf(string $name, mixed $value): string
    {
        if (!\is_array($value)) {
            return $name;
        }

        if (!\array_is_list($value)) {
            $firstKey = \array_key_first($value);

            return $name . '[' . (string) $firstKey . ']';
        }

        $first = $value[0] ?? null;

        return \is_array($first)
            ? $this->spellingOf($name . '[]', $first)
            : $name . '[]';
    }

    /**
     * The spelling this operation accepts for the parameter that name refers to, or null when
     * it refers to none.
     *
     * PHP strips the brackets when parsing, so a value that arrived under `foo[]` is
     * indistinguishable from one under `foo` except by its own shape — which is why the
     * question is asked of the *name* and answered from the registry, rather than inferred
     * from what arrived.
     */
    private function acceptedSpellingOf(OperationName $operation, string $name): ?string
    {
        foreach ([$name, $name . '[]'] as $candidate) {
            if ($this->queryParameters->accepts($operation, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
