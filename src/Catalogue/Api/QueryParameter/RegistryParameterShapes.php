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

            // PHP strips the brackets when parsing, so a value that arrived under `foo[]` is
            // indistinguishable from one under `foo` except by its own shape. That is why the
            // check is on the shape rather than on the spelling: the spelling is gone.
            $isArray = \is_array($value);
            $wireName = $isArray ? $name . '[]' : $name;

            if (!$this->queryParameters->accepts($operation, $wireName)) {
                // Either an unknown name, which the unknown-name check reports with its own
                // remedy, or an accepted name in the wrong shape — which is this check's
                // business only when the *other* spelling of it is accepted.
                $otherSpelling = $isArray ? $name : $name . '[]';

                if ($this->queryParameters->accepts($operation, $otherSpelling)) {
                    $problems[] = new MisshapedQueryParameter($wireName, $otherSpelling, $allowed);
                }
            }
        }

        return $problems;
    }
}
