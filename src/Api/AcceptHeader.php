<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Symfony\Component\HttpFoundation\Request;

/**
 * Reads a content-negotiation header as the list of alternatives it is.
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
class AcceptHeader
{
    /**
     * A range excluded with `q=0` — "not this one", which is a rejection and not a ranking.
     * Matched on the range rather than on the sorted output because Symfony's parser keeps
     * `q=0` entries in the list, merely last, which is exactly the reading that is wrong.
     */
    private const string EXPLICITLY_REJECTED_PATTERN = '#^\s*(?<type>[^;\s]+)\s*;.*\bq\s*=\s*0(?:\.0{0,3})?\s*(?:;|$)#i';

    private const string ACCEPT = 'Accept';

    private const string ACCEPT_LANGUAGE = 'Accept-Language';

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
        $rejected = self::explicitlyRejected($request, self::ACCEPT);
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
     * The media types the request refused outright with `q=0`, lower-cased, so a wildcard it
     * also sent is never answered with one of them.
     *
     * @return array<string, true>
     */
    public static function rejectedMediaTypes(Request $request): array
    {
        return self::explicitlyRejected($request, self::ACCEPT);
    }

    /**
     * The language tags `Accept-Language` rejected outright, each as `getLanguages()` would
     * spell it.
     *
     * `Request::getLanguages()` keeps a `q=0` entry in its list, merely ranked last — the
     * same reading that was wrong for `Accept`, and wrong here for the same reason: a client
     * writing `pl;q=0` has said it will *not* take Polish, so answering in Polish serves it
     * something it refused.
     *
     * The rejected tags are read back out of `getLanguages()` rather than off the raw header,
     * because Symfony canonicalises on the way through and a caller comparing against the raw
     * spelling misses whatever it rewrote: `de_AT;q=0` arrives as `de-AT`, `de-AT-1996;q=0`
     * loses its variant subtag, and a grandfathered `i-cherokee;q=0` loses its prefix — each
     * a rejection that then matches nothing and is served. So the header is parsed only to
     * learn *which* ranges carry `q=0`, and the tags themselves come from the same place the
     * caller's do.
     *
     * @return array<string, true> keyed by the hyphenated, lower-cased tag
     */
    public static function rejectedLanguages(Request $request): array
    {
        $rejectedRanges = self::explicitlyRejected($request, self::ACCEPT_LANGUAGE);

        if ($rejectedRanges === []) {
            return [];
        }

        // One request per rejected range, so each is canonicalised exactly as the accepted
        // ones are — Symfony offers no public canonicaliser to call directly.
        $rejected = [];

        foreach (\array_keys($rejectedRanges) as $range) {
            $probe = new Request();
            $probe->headers->set(self::ACCEPT_LANGUAGE, $range);

            foreach ($probe->getLanguages() as $language) {
                $rejected[\strtolower(\str_replace('_', '-', $language))] = true;
            }
        }

        return $rejected;
    }

    /**
     * @return array<string, true>
     */
    private static function explicitlyRejected(Request $request, string $header): array
    {
        $rejected = [];

        foreach (\explode(',', $request->headers->get($header) ?? '') as $range) {
            if (\preg_match(self::EXPLICITLY_REJECTED_PATTERN, $range, $matches) === 1) {
                $rejected[\strtolower($matches['type'])] = true;
            }
        }

        return $rejected;
    }
}
