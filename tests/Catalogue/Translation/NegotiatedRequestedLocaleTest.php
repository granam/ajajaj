<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Translation;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Translation\NegotiatedRequestedLocale;
use Ajajaj\Catalogue\Translation\ServedLocales;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The negotiation itself, away from a database and a kernel — so a case that reads oddly
 * can be added without a fixture, and so what breaks names the negotiation rather than an
 * endpoint that happens to use it.
 */
class NegotiatedRequestedLocaleTest extends TestCase
{
    private const string DEFAULT_LOCALE = 'cs';

    private function negotiator(): NegotiatedRequestedLocale
    {
        // The shop default is deliberately *not* first, and nor is it last. `findAll()`
        // imposes no order, so a negotiation that answers a miss with "the first served
        // locale" passes against a table that happens to start with the default and serves
        // the whole anonymous catalogue in another language after a re-seed.
        $served = new class implements ServedLocales {
            /** @return array<string, Locale> */
            public function all(): array
            {
                $german = new Locale('de');

                return [
                    'de' => $german,
                    'de-AT' => new Locale('de-AT', parent: $german),
                    'pl' => new Locale('pl'),
                    'cs' => new Locale('cs', default: true),
                    'sk' => new Locale('sk'),
                ];
            }

            /** @return list<string> */
            public function codes(): array
            {
                return \array_keys($this->all());
            }
        };

        return new NegotiatedRequestedLocale($served, self::DEFAULT_LOCALE);
    }

    private function localeFor(string $acceptLanguage): string
    {
        $request = Request::create('/');
        $request->headers->set('Accept-Language', $acceptLanguage);

        return $this->negotiator()->of($request);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function negotiations(): iterable
    {
        yield 'a served locale is itself' => ['pl', 'pl'];

        // The defect this was written for: a region of a language we serve is a request for
        // that language, not for something unserved.
        yield 'a regional tag reaches its base language' => ['pl-PL', 'pl'];

        // What real clients send. A client naming plain Polish as its next acceptable
        // alternative has said in so many words that Polish will do.
        yield 'a regional tag listing its base language' => ['pl-PL,pl;q=0.9', 'pl'];

        // Hyphenated, because that is how the locale table spells it — Symfony's underscored
        // canonical form matches no row and would fall past de-AT's own parent hop.
        yield 'a served regional locale keeps its own identity' => ['de-AT', 'de-AT'];

        // RFC 9110 §12.5.4: no preference at all. Serving the default is then an answer
        // rather than a fallback, which is what stops the response disclosing one.
        yield 'a wildcard is no preference' => ['*', self::DEFAULT_LOCALE];

        yield 'a tag naming nothing served' => ['zz', self::DEFAULT_LOCALE];
        yield 'a region of a language nothing serves' => ['fr-CA', self::DEFAULT_LOCALE];

        // Case is not significant in a language tag (RFC 5646 §2.1.1), so a client shouting
        // its region must not be answered differently from one that does not.
        yield 'case is not significant' => ['PL-pl', 'pl'];

        // A client asking for plain German means German, not the Austrian variant that
        // happens to be served. Answering de-AT here hands one country's text to another
        // and skips the chain hop that would have made the choice deliberately.
        yield 'a base language is not answered with a served region of it' => ['de', 'de'];

        // The same in the case that has nowhere better to go: de-DE is not served, so it
        // narrows to de rather than sideways to another region.
        yield 'an unserved region narrows rather than sidesteps' => ['de-DE', 'de'];

        // An exactly-served regional locale still wins over its own base language, which
        // is what the narrowing must not undo.
        yield 'an exact regional match beats narrowing' => ['de-AT,de;q=0.9', 'de-AT'];

        // RFC 9110 §12.5.4 makes q=0 a rejection, not the weakest preference.
        yield 'a rejected language is not served' => ['pl;q=0', self::DEFAULT_LOCALE];
        yield 'a rejected language yields to the next' => ['pl;q=0, sk', 'sk'];

        // Only the spelling actually rejected is refused: the client ruled out Polish as
        // written for Poland, not Polish itself.
        yield 'rejecting a region leaves its base language' => ['pl-PL;q=0, pl', 'pl'];

        // A rejection stops that tag narrowing, but not the next alternative.
        yield 'a rejected region does not block a later base language' => ['de-AT;q=0, de', 'de'];

        // Symfony leaves a rejected tag out of its list, so a rejection is tested only when
        // another tag leads to it.
        yield 'a tag does not narrow to a rejected base language' => ['pl-PL, pl;q=0', self::DEFAULT_LOCALE];

        // Symfony rewrites both tags to de_AT, so a rejection compared in its raw spelling
        // would match nothing: the first differs in the separator, the second in the variant.
        yield 'an underscored rejection still rejects' => ['de-AT-1901, de_AT;q=0', self::DEFAULT_LOCALE];
        yield 'a rejection with a variant subtag still rejects' => ['de-AT-1901, de-AT-1996;q=0', self::DEFAULT_LOCALE];
    }

    #[Test]
    #[DataProvider('negotiations')]
    public function it_answers_with_a_locale_the_shop_serves(string $acceptLanguage, string $expected): void
    {
        self::assertSame($expected, $this->localeFor($acceptLanguage));
    }

    /**
     * A console command, an import, a message consumer: there is no request to negotiate
     * from, and the shop default is the only locale that can be meant.
     */
    #[Test]
    public function without_a_request_it_answers_with_the_shop_default(): void
    {
        self::assertSame(self::DEFAULT_LOCALE, $this->negotiator()->of(null));
    }

    /**
     * A client sending no Accept-Language has expressed no preference, which is the same
     * question the wildcard asks and must get the same answer.
     */
    #[Test]
    public function a_request_naming_no_language_answers_with_the_shop_default(): void
    {
        self::assertSame(self::DEFAULT_LOCALE, $this->negotiator()->of(Request::create('/')));
    }

    /**
     * The separator is the whole of what Symfony changes, and it must not escape: BCP 47
     * writes a hyphen, `Accept-Language` and `Content-Language` carry one, and the locale
     * table stores one. The underscore is an implementation detail of the negotiation.
     */
    #[Test]
    public function it_never_answers_with_symfonys_underscored_spelling(): void
    {
        self::assertStringNotContainsString('_', $this->localeFor('de-AT'));
    }
}
