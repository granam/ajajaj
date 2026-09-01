<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Catalogue\Source\ResolvedFilter;

/**
 * Everything a response depends on, folded into one string.
 *
 * **Nothing consumes this yet, and that is deliberate rather than an oversight.** There is no
 * response cache in the project — `docs/determinism-and-activation.md` still lists where one
 * would live as open — so this publishes the *contract* a cache must honour before anyone
 * builds one. The alternative is writing the key at the same time as the cache, when the
 * question "does the viewer belong in it?" is a detail competing with getting anything cached
 * at all, and the answer that ships is the one that was convenient. Same "designed in, not
 * implemented" shape as `Idempotency-Key` on the write API.
 *
 * The property it exists to protect: **a response computed for one viewer must never be served
 * to another.** That is not a caching optimisation, it is the difference between a catalogue
 * and a data leak, and it is unrecoverable once wrong — the wrong body is already in a shared
 * cache and every later request gets it.
 *
 * Computed at Build, which is the only moment it can be: the criteria are final there and
 * nothing has been queried yet, so a hit costs no database work.
 *
 * **Every component is length-prefixed rather than merely joined.** Concatenating with a
 * separator makes two genuinely different requests share a key the first time any component
 * can contain that separator — a locale is safe today, a filter value is not, and the failure
 * is one page of the catalogue silently answering for another. `ProjectionCoordinates` learned
 * the same lesson and encodes; this counts instead, which no value can forge.
 */
final readonly class PipelineCacheKey
{
    /**
     * The key for one request.
     *
     * Not hashed. A key that reads as itself is diagnosable in a cache dump and in a failing
     * test, and hashing is the cache's business — whatever store arrives may need a fixed
     * length, and it can hash this. Doing it here would trade a diagnosis for a checksum
     * before anyone needed the checksum.
     */
    public static function forContext(PipelineContext $context): string
    {
        return self::join([
            'v1',
            $context->locale,
            $context->currency,
            $context->viewer->cacheKeyPart(),
            self::criteria($context->criteria),
        ]);
    }

    /**
     * Criteria in a form two equal requests always agree on.
     *
     * Filters are sorted by name because a client naming them in another order is asking the
     * same question, and a key that disagreed would halve the hit rate for no reason. Sorting
     * is **not** sorted: its order is the answer's order, so two different orderings are two
     * different responses.
     */
    private static function criteria(Criteria $criteria): string
    {
        $filters = $criteria->filters();
        \ksort($filters);

        $parts = [
            self::join(['limit', (string) $criteria->limit()]),
            self::join(['after', $criteria->after() ?? '']),
            self::join(['count', $criteria->countMode()->value]),
        ];

        foreach ($filters as $field => $value) {
            // Scalars are spelled explicitly rather than cast: `true` and `'1'` are different
            // filters that (string) makes identical, and the same for `1.0` and `'1'`.
            $parts[] = self::join(['filter', $field, \get_debug_type($value), self::scalar($value)]);
        }

        foreach ($criteria->resolvedFilters() as $filter) {
            $parts[] = self::resolvedFilter($filter);
        }

        foreach ($criteria->sorting() as $sorting) {
            $parts[] = self::join(['sort', $sorting->field, $sorting->direction->value]);
        }

        return self::join($parts);
    }

    private static function resolvedFilter(ResolvedFilter $filter): string
    {
        $range = $filter->range;

        if ($range !== null) {
            return self::join([
                'resolved-range',
                $filter->field->value,
                $filter->coordinates->canonical(),
                $range->minimum === null ? '' : (string) $range->minimum,
                $range->maximum === null ? '' : (string) $range->maximum,
            ]);
        }

        // Sorted, because `anyOf` is a set: ticking two facet boxes in either order is one
        // question. The list keeps its order in Criteria because a source may care; a key
        // must not.
        $values = $filter->anyOf;
        \sort($values);

        return self::join([
            'resolved-any',
            $filter->field->value,
            $filter->coordinates->canonical(),
            ...$values,
        ]);
    }

    private static function scalar(string|int|float|bool $value): string
    {
        return match (true) {
            \is_bool($value) => $value ? 'true' : 'false',
            // var_export rather than a cast: it round-trips a float exactly, where (string)
            // loses precision and would make two different bounds share a key.
            \is_float($value) => \var_export($value, true),
            default => (string) $value,
        };
    }

    /**
     * @param list<string> $parts
     */
    private static function join(array $parts): string
    {
        return \implode('', \array_map(
            static fn(string $part): string => \strlen($part) . ':' . $part,
            $parts,
        ));
    }
}
