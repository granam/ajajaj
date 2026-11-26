<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\QueryParameter;

use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameterRegistry;
use Ajajaj\Catalogue\Api\QueryParameter\Exceptions\QueryParameterHasWrongShape;

readonly class RegistryParameterShapes implements ParameterShapes
{
    public function __construct(
        private QueryParameterRegistry $queryParameters,
    ) {}

    public function refuseValuesOfWrongShape(array $query, OperationName $operation): array
    {
        $allowed = $this->queryParameters->acceptedNames($operation);
        $problems = [];

        foreach ($query as $name => $value) {
            $accepted = $this->acceptedSpellingOf($operation, (string) $name);

            if ($accepted === null) {
                // An unknown name, which the unknown-name check reports with its own remedy.
                continue;
            }

            $sent = $this->spellingOf($name, $value);

            if ($sent !== $accepted) {
                $problems[] = new QueryParameterHasWrongShape($sent, $accepted, $allowed);
            }
        }

        return $problems;
    }

    public function spellingOf(string|int $name, mixed $value): string
    {
        // Cast because PHP turns a numeric-string query key into an int — `?1[]=x` would
        // otherwise be concatenated as an int and compared against the string names the
        // registry holds.
        $name = (string) $name;

        if (!\is_array($value)) {
            return $name;
        }

        if (!\array_is_list($value)) {
            // The first key the client actually *wrote*, not simply the first key present.
            // PHP merges `availability[]=a&availability[x]=b` into one array whose first key
            // is `0` — a spelling that appears nowhere in the query, so blaming it sends a
            // client looking for a token it never sent. A `[]` member is indistinguishable
            // from an explicit `[0]` after parsing, so the offending key is the first
            // non-sequential one: that is the one that cannot have come from `[]`.
            return $name . '[' . $this->firstUnexpectedKey($value) . ']';
        }

        // Every member, not just the first. Sampling `$value[0]` called
        // `?availability[]=in_stock&availability[][]=x` a well-formed list — its first member
        // is a scalar — so the nested second member reached code that could only assume it
        // had been refused, and a pure client mistake answered 500. Any nested member makes
        // the whole value nested, whichever position it arrived in.
        foreach ($value as $member) {
            if (\is_array($member)) {
                return $this->spellingOf($name . '[]', $member);
            }
        }

        return $name . '[]';
    }

    /**
     * The first key that cannot have been written as `[]`.
     *
     * `[]` yields 0, 1, 2 … in order, so any key departing from that sequence was spelled out
     * by the client and is the one to name.
     *
     * @param non-empty-array<array-key, mixed> $value a list has no unexpected key, so only a
     *                                                 keyed array is ever asked — and a keyed
     *                                                 array is never empty, since `[]` is a list
     */
    private function firstUnexpectedKey(array $value): string|int
    {
        $position = 0;

        foreach (\array_keys($value) as $key) {
            if ($key !== $position) {
                return $key;
            }

            ++$position;
        }

        // Unreachable: a key sequence with no departure from 0, 1, 2 … is a list, and a list
        // never reaches here. Stated rather than left to fall off the end, so the impossible
        // case has a defined value instead of a TypeError.
        return \array_key_first($value);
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
