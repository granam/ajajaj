<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\QueryParameter;

use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameterRegistry;
use Ajajaj\Catalogue\Api\Exceptions\QueryParameterUnknown;
use Ajajaj\Catalogue\Api\QueryParameter\Exceptions\QueryParameterHasWrongShape;
use Ajajaj\Catalogue\Api\QueryParameter\Exceptions\QueryParameterRepeated;
use Symfony\Component\HttpFoundation\Request;

/**
 * Parses each pair of the raw query string on its own with `parse_str()`, PHP's own parser, and
 * compares it with the parsed query: a pair that parses to nothing was dropped, and a name whose
 * pairs carried more values than the parsed query holds was overwritten.
 */
readonly class RawQueryParsingLosses implements ParsingLosses
{
    /**
     * @see config/packages/query_parsing_losses.yaml decides $refuseLosses per environment
     */
    public function __construct(
        private QueryParameterRegistry $queryParameters,
        private ParameterShapes $parameterShapes,
        private bool $refuseLosses,
    ) {}

    public function refuseInputLostInParsing(Request $request, OperationName $operation): array
    {
        if (!$this->refuseLosses) {
            return [];
        }

        // The server bag, never getQueryString(): Symfony normalises that by parsing it, which
        // collapses a repeated key too.
        $rawQuery = $request->server->get('QUERY_STRING');

        if (!\is_string($rawQuery) || $rawQuery === '') {
            return [];
        }

        // Only the pairs PHP read: past `max_input_vars` it ignores the rest, a loss not judged here.
        $pairs = \array_slice(
            \array_filter(\explode('&', $rawQuery), static fn(string $pair): bool => $pair !== ''),
            0,
            \max(0, (int) \ini_get('max_input_vars')),
        );
        $parsedQuery = $request->query->all();

        // Only a query bag PHP built from this very string can be compared with it: a duplicated
        // request keeps its parent's `QUERY_STRING` beside a query of its own.
        if ($this->parsed(\implode('&', $pairs)) !== $parsedQuery) {
            return [];
        }

        /** @var array<array-key, non-empty-list<string>> $sentKeysByName */
        $sentKeysByName = [];

        /** @var array<array-key, true> $namesNestedTooDeep */
        $namesNestedTooDeep = [];

        /** @var list<array{string|int|null, string}> $droppedKeys */
        $droppedKeys = [];

        foreach ($pairs as $pair) {
            [$nameOfKey, $sentKey] = $this->keyOf($pair);

            $name = \array_key_first($this->parsed($pair));

            if ($name !== null) {
                $sentKeysByName[$name][] = $sentKey;

                continue;
            }

            if ($nameOfKey !== null) {
                $namesNestedTooDeep[$nameOfKey] = true;
            }

            $droppedKeys[] = [$nameOfKey, $sentKey];
        }

        $mistakes = [];

        // PHP deletes a whole variable at a key nested too deep, so what else that name lost is
        // left for the next answer, once the deep key is gone; the deep key is its problem now.
        foreach (\array_diff_key($sentKeysByName, $namesNestedTooDeep) as $name => $sentKeys) {
            $mistakes[] = $this->overwritten((string) $name, $sentKeys, $parsedQuery, $operation);
        }

        foreach ($droppedKeys as [$name, $sentKey]) {
            $mistakes[] = $this->dropped($name, $sentKey, $operation);
        }

        return $this->distinct(\array_filter($mistakes), $parsedQuery, $operation);
    }

    /**
     * Silenced because with `display_errors` off PHP warns about every key nested too deep, which
     * is input this class exists to read, and this check should add no warning of its own.
     *
     * @return array<array-key, mixed>
     */
    private function parsed(string $query): array
    {
        @\parse_str($query, $parsed);

        return $parsed;
    }

    /**
     * What one name's pairs lost, judged against what PHP kept of them.
     *
     * @param non-empty-list<string>  $sentKeys
     * @param array<array-key, mixed> $parsedQuery
     *
     * @return array{string, QueryParameterHasWrongShape|QueryParameterRepeated|QueryParameterUnknown}|null
     *                                                    a key naming the mistake once, and the problem
     */
    private function overwritten(string $name, array $sentKeys, array $parsedQuery, OperationName $operation): ?array
    {
        $accepted = $this->queryParameters->acceptedSpellingOf($operation, $name);
        $allowed = $this->queryParameters->acceptedNames($operation);

        if ($accepted === null) {
            return [$this->unknownMistake($name), new QueryParameterUnknown($this->published($sentKeys[0]), $allowed)];
        }

        $spelling = $this->parameterShapes->spellingOf($name, $parsedQuery[$name]);

        if ($spelling !== $accepted) {
            return [$this->shapeMistake($spelling), new QueryParameterHasWrongShape($this->published($spelling), $accepted, $allowed)];
        }

        if (\count($sentKeys) <= $this->valueCount($parsedQuery[$name])) {
            return null;
        }

        // The overwrite came from a spelling other than the accepted one — `limit[]` beside
        // `limit`, `availability[0]` after `availability[]` — so that spelling is the mistake.
        foreach ($sentKeys as $sentKey) {
            if ($sentKey !== $accepted) {
                return [$this->shapeMistake($sentKey), new QueryParameterHasWrongShape($this->published($sentKey), $accepted, $allowed)];
            }
        }

        return ['repeated' . "\0" . $accepted, new QueryParameterRepeated($accepted, \count($sentKeys))];
    }

    /**
     * Judged as the same key would be at a depth PHP still parses, so the answer does not
     * depend on `max_input_nesting_level`.
     *
     * @return array{string, QueryParameterHasWrongShape|QueryParameterUnknown}
     */
    private function dropped(string|int|null $name, string $sentKey, OperationName $operation): array
    {
        $accepted = $name === null ? null : $this->queryParameters->acceptedSpellingOf($operation, (string) $name);
        $allowed = $this->queryParameters->acceptedNames($operation);

        if ($accepted === null) {
            return [$this->unknownMistake($name ?? "\0" . $sentKey), new QueryParameterUnknown($this->published($sentKey), $allowed)];
        }

        return [$this->shapeMistake($sentKey), new QueryParameterHasWrongShape($this->published($sentKey), $accepted, $allowed)];
    }

    /**
     * One problem per mistake, leaving out what the unknown-name and shape checks already report
     * from the parsed query.
     *
     * @param array<array{string, QueryParameterHasWrongShape|QueryParameterRepeated|QueryParameterUnknown}> $mistakes
     * @param array<array-key, mixed>                                                                         $parsedQuery
     *
     * @return list<QueryParameterHasWrongShape|QueryParameterRepeated|QueryParameterUnknown>
     */
    private function distinct(array $mistakes, array $parsedQuery, OperationName $operation): array
    {
        $reported = [];

        foreach ($parsedQuery as $name => $value) {
            $reported[$this->unknownMistake($name)] = true;

            $accepted = $this->queryParameters->acceptedSpellingOf($operation, (string) $name);
            $spelling = $this->parameterShapes->spellingOf($name, $value);

            if ($accepted !== null && $spelling !== $accepted) {
                $reported[$this->shapeMistake($spelling)] = true;
            }
        }

        $problems = [];

        foreach ($mistakes as [$mistake, $problem]) {
            if (!isset($reported[$mistake])) {
                $reported[$mistake] = true;
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * An unknown name is one mistake however it was spelled, which is how the unknown-name check
     * already counts it.
     */
    private function unknownMistake(string|int $name): string
    {
        return 'unknown' . "\0" . $name;
    }

    private function shapeMistake(string $spelling): string
    {
        return 'shape' . "\0" . $spelling;
    }

    /**
     * The name PHP files a pair's key under (null for none, as in `=x` or `[x]=1`), and the key as
     * sent with that name in place of its own: PHP trims, cuts and mangles a name, and so does a problem.
     *
     * @return array{string|int|null, string}
     */
    private function keyOf(string $pair): array
    {
        // PHP ends a name at a NUL byte before it looks for brackets.
        $key = \explode("\0", \urldecode(\explode('=', $pair, 2)[0]), 2)[0];
        $bracket = \strpos($key, '[');
        $base = $bracket === false ? $key : \substr($key, 0, $bracket);

        $name = \array_key_first($this->parsed(\rawurlencode($base) . '='));
        $spelling = $name === null ? $key : $name . \substr($key, \strlen($base));

        return [$name, $spelling];
    }

    /**
     * A JSON problem cannot carry invalid UTF-8, so each invalid byte is percent-encoded, and in
     * such a key so is `%`; two mistakes are never merged for sharing this spelling.
     */
    private function published(string $spelling): string
    {
        if (\mb_check_encoding($spelling, 'UTF-8')) {
            return $spelling;
        }

        $encoded = '';
        $offset = 0;

        while ($offset < \strlen($spelling)) {
            foreach ([1, 2, 3, 4] as $size) {
                $character = \substr($spelling, $offset, $size);

                if ($character !== '%' && \mb_check_encoding($character, 'UTF-8')) {
                    $encoded .= $character;
                    $offset += $size;

                    continue 2;
                }
            }

            $encoded .= \rawurlencode($spelling[$offset]);
            ++$offset;
        }

        return $encoded;
    }

    private function valueCount(mixed $value): int
    {
        if (!\is_array($value)) {
            return 1;
        }

        return \array_sum(\array_map($this->valueCount(...), $value));
    }
}
