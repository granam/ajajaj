<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Symfony\Component\HttpFoundation\Request;

/**
 * Reads an Accept header as the list of alternatives it is.
 *
 * Both negotiators need the same two things from it and got them differently: the version
 * negotiator matched a regex against the raw header string, so it saw only the first vendor
 * type and decided the outcome by the order a client happened to write its alternatives in;
 * the format negotiator asked willdurand/negotiation, which reads `q=0` as a weak preference
 * rather than the explicit rejection RFC 9110 §12.5.1 defines it as. Both were wrong in the
 * same direction — serving a client something it had said it would not take.
 *
 * Parsing lives here so the two agree by construction. Getting it right twice is the failure
 * mode, not getting it wrong once.
 */
final class AcceptHeader
{
    /**
     * A range excluded with `q=0` — "not this one", which is a rejection and not a ranking.
     * Matched on the range rather than on the sorted output because Symfony's parser keeps
     * `q=0` entries in the list, merely last, which is exactly the reading that is wrong.
     */
    private const string EXPLICITLY_REJECTED = '#^\s*(?<type>[^;\s]+)\s*;.*\bq\s*=\s*0(?:\.0+)?\s*(?:;|$)#i';

    /**
     * The media types the request will accept, most preferred first, with anything it
     * explicitly rejected removed and every media-range parameter dropped.
     *
     * Symfony does the q-value sorting, which is the part worth not repeating — the header's
     * grammar allows quoted strings and whitespace a naive split reads wrongly. It does *not*
     * strip parameters, though: `*\/*; charset=utf-8` comes back as `*\/*;charset=utf-8`, so a
     * caller comparing against a bare media type silently matches nothing. That is the shape
     * PhpStorm's HTTP client sends, and it is the reason API Platform carries a wildcard retry
     * of its own; stripping here is the same fix applied once, for both negotiators.
     *
     * @return list<string>
     */
    public static function acceptableMediaTypes(Request $request): array
    {
        $rejected = self::explicitlyRejected($request);
        $acceptable = [];

        foreach ($request->getAcceptableContentTypes() as $mediaRange) {
            $mediaType = \strtolower(\trim(\explode(';', $mediaRange, 2)[0]));

            if ($mediaType !== '' && !isset($rejected[$mediaType])) {
                $acceptable[] = $mediaType;
            }
        }

        return $acceptable;
    }

    /**
     * @return array<string, true>
     */
    private static function explicitlyRejected(Request $request): array
    {
        $rejected = [];

        foreach (\explode(',', $request->headers->get('Accept') ?? '') as $range) {
            if (\preg_match(self::EXPLICITLY_REJECTED, $range, $matches) === 1) {
                $rejected[\strtolower($matches['type'])] = true;
            }
        }

        return $rejected;
    }
}
