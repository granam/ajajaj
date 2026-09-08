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
            self::locale($context->locale),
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
        // SORT_STRING, not the default SORT_REGULAR, which compares numeric-looking strings
        // *numerically*: "1e2" and "100" then compare equal, so their order is decided by
        // input order rather than by the sort, and one filter set produces two keys. PHP has
        // also already coerced a numeric field name to int as an array key, so the comparison
        // is genuinely reachable with client-supplied names.
        \ksort($filters, \SORT_STRING);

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

        // Sorted, unlike `sorting()` below and for the opposite reason: Criteria keeps these
        // as a list because a field may be constrained twice, not because their order means
        // anything to the answer. Two hooks appending a resolved filter in either order ask
        // one question — and hook order is a graph the client does not control, so leaving it
        // unnormalised would halve a cache's hit rate invisibly.
        $resolved = \array_map(self::resolvedFilter(...), $criteria->resolvedFilters());
        \sort($resolved, \SORT_STRING);

        foreach ($resolved as $filter) {
            $parts[] = $filter;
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
        // SORT_STRING for the same reason as the filter names above: with SORT_REGULAR two
        // numeric-looking values that compare equal keep their input order, so one facet
        // selection yields two keys. Availability's values are non-numeric today, which is
        // exactly why this would go unnoticed until a brand or size facet arrives.
        \sort($values, \SORT_STRING);

        return self::join([
            'resolved-any',
            $filter->field->value,
            $filter->coordinates->canonical(),
            ...$values,
        ]);
    }

    /**
     * The locale, reduced to something whose cardinality is bounded.
     *
     * A second bound rather than the only one. Locales now reach a context negotiated
     * against the served-locale table, so a tag naming nothing this shop serves already
     * arrives as the shop default and cannot multiply entries. This holds for whoever
     * builds a context by hand — an import, a console command, a plugin resolving a locale
     * of its own — where nothing has negotiated anything.
     *
     * Shaped rather than checked against the Locale table, deliberately: this class knows
     * nothing about the catalogue, and a database round trip to build a cache key would cost
     * more than the cache saves. Anything that is not shaped like a language tag collapses to
     * one bucket, which is correct rather than merely cheap: such a request gets the shop's
     * default translation anyway.
     */
    private static function locale(string $locale): string
    {
        // BCP 47 as the locale table spells it: a hyphen separator, and at most a language
        // plus a handful of subtags. An underscore is Symfony's internal spelling and is
        // accepted too, so a context built from a raw negotiation result — rather than
        // through RequestedLocale, which converts it — is not silently pooled with junk.
        if (\preg_match('/^[A-Za-z]{2,8}(?:[-_][A-Za-z0-9]{1,8}){0,3}$/', $locale) !== 1) {
            return 'unrecognised-locale';
        }

        // Normalised, not returned verbatim: accepting two separators without folding them
        // is how one response becomes two entries, which is the multiplication this method
        // exists to bound rather than cause. Case goes the same way — RFC 5646 §2.1.1 makes
        // it insignificant, so `de-AT` and `DE-at` are one request.
        return \strtolower(\str_replace('_', '-', $locale));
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
