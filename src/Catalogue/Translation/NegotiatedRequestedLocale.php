<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Translation;

use Ajajaj\Api\AcceptHeader;
use Symfony\Component\HttpFoundation\Request;

final readonly class NegotiatedRequestedLocale implements RequestedLocale
{
    public function __construct(
        private ServedLocales $servedLocales,
        private string $defaultLocale,
    ) {}

    /**
     * Taken raw, `Accept-Language` answers with whatever the client wrote, so a tag naming
     * no locale this shop serves became a locale in its own right: `pl-PL` matched no
     * translation and no `locale` row, and fell to the shop default past the Polish text it
     * had asked for. `*` — which RFC 9110 §12.5.4 defines as *no* preference — became the
     * literal locale `"*"`, so the response then disclosed a fallback from a language
     * nobody had requested.
     *
     * Matched here rather than by `Request::getPreferredLanguage($served)`, which looks
     * like the whole answer and is not. It ends in `return $locales[0]`, so it never
     * reports a miss: an unmatched request is answered with whatever row `findAll()`
     * returned first, which PostgreSQL does not order — a re-seed or a restore silently
     * serves the whole anonymous catalogue in another language, as a well-formed 200. And
     * it matches with `str_starts_with($served, $combination)`, so a served `de-AT`
     * answers a client asking for plain `de`, handing an Austrian text to a German one
     * instead of letting the locale chain hop `de-AT → de → default` deliberately.
     *
     * So the tag is narrowed to its base language ourselves, longest first, and a miss is
     * a miss: the shop default is a decision, not the first row of a table.
     *
     * A `q=0` tag is skipped rather than ranked last, which is the same reading `Accept`
     * already gets here — `getLanguages()` keeps such an entry in its list, so `pl;q=0`
     * would otherwise be answered in the one language the client said it would not take.
     */
    public function of(?Request $request): string
    {
        if ($request === null) {
            return $this->defaultLocale;
        }

        $served = $this->servedLocales->codes();

        // Read once, not per tag: the header does not change while it is being walked.
        $rejected = AcceptHeader::rejectedLanguages($request);

        foreach ($request->getLanguages() as $language) {
            // Symfony canonicalises a negotiated tag to its own internal spelling, whose
            // separator is an underscore, while locales are stored hyphenated as BCP 47
            // writes them and as Accept-Language and Content-Language carry them. The
            // hyphen is the published form; the underscore must not escape into the model.
            $tag = \str_replace('_', '-', $language);

            // A region of a language we serve is a request for that language, so `pl-PL`
            // reaches `pl` — but only after an exactly-served `pl-PL` would have won.
            while ($tag !== '') {
                if (isset($rejected[\strtolower($tag)])) {
                    break;
                }

                foreach ($served as $servedLocale) {
                    // Case is not significant in a language tag (RFC 5646 §2.1.1), so a
                    // client shouting its region is not a different client.
                    if (\strcasecmp($servedLocale, $tag) === 0) {
                        return $servedLocale;
                    }
                }

                $lastHyphen = \strrpos($tag, '-');
                $tag = $lastHyphen === false ? '' : \substr($tag, 0, $lastHyphen);
            }
        }

        return $this->defaultLocale;
    }
}
