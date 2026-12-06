<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

class ProductEndpointTest extends WorkerModeWebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        // Austrian German, which is the only locale here that is both regional and served,
        // so it is the one case where the negotiated tag has to survive as a locale code
        // rather than collapsing to its base language.
        $german = new Locale('de');
        $entityManager->persist($german);
        $entityManager->persist(new Locale('de-AT', parent: $german));

        $entityManager->persist(new Locale('pl'));

        // The shop default is persisted last on purpose: `findAll()` imposes no order, so a
        // negotiation answering an unmatched header with "the first served locale" must not
        // be able to pass here by coincidence.
        $czech = new Locale('cs', default: true);
        $entityManager->persist($czech);
        $entityManager->persist(new Locale('sk', parent: $czech));

        $translated = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $translated->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Popis.');
        $translated->translate('pl', 'Krem kolagenowy', 'krem-kolagenowy');
        $translated->translate('de', 'Kollagencreme', 'kollagencreme');
        $entityManager->persist($translated);

        $czechOnly = new Product('1350', new Money(62000, 'CZK'), FixedClock::instant());
        $czechOnly->translate('cs', 'Liftingový krém', 'liftingovy-krem', 'Popis.');
        // Unsellable, so both availability states are reachable from these fixtures.
        $czechOnly->getDefaultVariant()->setAvailable(false);
        $entityManager->persist($czechOnly);

        $entityManager->flush();
    }

    /**
     * @param array<string, string> $server
     *
     * @return array<string, mixed>
     */
    private function get(string $uri, array $server = []): array
    {
        $this->client->request('GET', $uri, server: $server);

        return ResponseBody::json($this->client->getResponse());
    }

    #[Test]
    public function it_publishes_a_product_by_its_merchant_code_not_its_uuid(): void
    {
        $product = $this->get('/products/1560');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('1560', $product['code']);
        self::assertArrayNotHasKey('id', $product);
    }

    /**
     * A string enum value, never a boolean or a count. P0 knows only these two states, and
     * publishing `true`/`false` would have to break every client the day backorder arrives.
     */
    #[Test]
    public function it_publishes_availability_as_a_state_not_a_flag(): void
    {
        self::assertSame('in_stock', $this->get('/products/1560')['availability']);
        self::assertSame('out_of_stock', $this->get('/products/1350')['availability']);
    }

    #[Test]
    public function it_reports_price_in_minor_units_with_its_currency(): void
    {
        $product = $this->get('/products/1560');

        self::assertSame(47000, $product['price']);
        self::assertSame('CZK', $product['currency']);
        self::assertTrue($product['priceIncludesTax']);
    }

    #[Test]
    public function a_fully_translated_product_says_nothing_about_fallback(): void
    {
        $product = $this->get('/products/1560', ['HTTP_ACCEPT_LANGUAGE' => 'pl']);

        self::assertSame('Krem kolagenowy', $product['name']);
        self::assertArrayNotHasKey('fallback', $product);
    }

    /**
     * The behaviour that distinguishes this core: every surveyed core falls back
     * silently, which makes a half-translated catalogue look finished.
     */
    #[Test]
    public function an_untranslated_product_discloses_the_locale_it_fell_back_to(): void
    {
        $product = $this->get('/products/1350', ['HTTP_ACCEPT_LANGUAGE' => 'pl']);

        self::assertSame('Liftingový krém', $product['name']);
        self::assertSame('cs', $product['fallback']['name']);
    }

    #[Test]
    public function it_follows_the_parent_locale_before_the_shop_default(): void
    {
        $product = $this->get('/products/1560', ['HTTP_ACCEPT_LANGUAGE' => 'sk']);

        self::assertSame('Kolagenový krém', $product['name']);
        self::assertSame('cs', $product['fallback']['name']);
    }

    /**
     * A regional tag reaches the translation of the language it is a region of.
     *
     * `pl-PL` names no locale this shop serves, so the language it names is the whole of
     * what the client asked for and Polish is an answer rather than a fallback from one.
     */
    #[Test]
    public function a_regional_tag_reaches_its_base_language(): void
    {
        $product = $this->get('/products/1560', ['HTTP_ACCEPT_LANGUAGE' => 'pl-PL']);

        self::assertSame('Krem kolagenowy', $product['name']);
        self::assertArrayNotHasKey('fallback', $product);
    }

    /**
     * The form real clients send: a region first, its bare language named as the next
     * acceptable alternative. It reads most clearly as a bug, because the client has said
     * in so many words that Polish will do.
     */
    #[Test]
    public function a_regional_tag_listing_its_base_language_reaches_that_translation(): void
    {
        $product = $this->get('/products/1560', ['HTTP_ACCEPT_LANGUAGE' => 'pl-PL,pl;q=0.9']);

        self::assertSame('Krem kolagenowy', $product['name']);
        self::assertArrayNotHasKey('fallback', $product);
    }

    /**
     * `*` is RFC 9110 §12.5.4's way of saying no language preference at all, so the shop
     * default is the answer rather than something fallen back to. Disclosing a fallback
     * here is a false positive for any client using the member to decide whether to show a
     * "translation unavailable" notice, or to log gaps in translation coverage.
     */
    #[Test]
    public function a_wildcard_is_answered_without_disclosing_a_fallback(): void
    {
        $product = $this->get('/products/1350', ['HTTP_ACCEPT_LANGUAGE' => '*']);

        self::assertSame('Liftingový krém', $product['name']);
        self::assertArrayNotHasKey('fallback', $product);
    }

    /**
     * A tag naming no locale this shop serves is not a request that went unmet: there was
     * never a translation to fall back *from*. Asserted at the endpoint rather than only on
     * the negotiator, because the negotiation being right and the response still disclosing
     * are separate failures — this is the one a client would see.
     *
     * The half-translated product is the one asserted on, so that what fails is the
     * disclosure. Product 1560 carries a Czech translation, so a tag wrongly resolving to
     * a locale it is also translated into is caught by the name instead — the test still
     * fails, but reports a mismatched name rather than the fallback key it is named for.
     * Product 1350 exists only in Czech, so any other served locale discloses a fallback.
     */
    #[Test]
    public function a_tag_naming_nothing_served_discloses_no_fallback(): void
    {
        $product = $this->get('/products/1350', ['HTTP_ACCEPT_LANGUAGE' => 'zz']);

        self::assertSame('Liftingový krém', $product['name']);
        self::assertArrayNotHasKey('fallback', $product);
    }

    /**
     * A served regional locale keeps its own identity instead of collapsing to its base
     * language, so its parent hop is the one that answers.
     *
     * Symfony canonicalises a negotiated tag with an underscore, which matches no locale
     * row — so without the separator being put back this falls past `de` to the shop
     * default, and the parent chain the locale table describes is unreachable.
     */
    #[Test]
    public function a_served_regional_locale_follows_its_own_parent(): void
    {
        $product = $this->get('/products/1560', ['HTTP_ACCEPT_LANGUAGE' => 'de-AT']);

        self::assertSame('Kollagencreme', $product['name']);

        $fallback = $product['fallback'];
        self::assertIsArray($fallback);
        self::assertSame('de', $fallback['name']);
    }

    #[Test]
    public function an_unknown_code_is_not_found(): void
    {
        $this->client->request('GET', '/products/9999');

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    /**
     * A currency the shop does not price in is a request we cannot represent, not a
     * server fault — the same reasoning as an unsupported API version.
     */
    #[Test]
    public function an_unpriced_currency_is_refused_rather_than_converted(): void
    {
        $this->client->request('GET', '/products/1560?currency=EUR');

        self::assertSame(406, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The same failure as on the collection endpoint, and it has to be fixed in both: this
     * one reads `currency` through the same `getString()`, which throws before the provider
     * can say anything about the accepted set.
     *
     * Reported against this endpoint's own accepted names, not the collection's — a client
     * correcting a mistake here must not be pointed at `limit`, which this endpoint also
     * refuses.
     */
    #[Test]
    public function a_list_under_a_single_value_name_is_refused(): void
    {
        $this->client->request('GET', '/products/1560?currency[]=CZK');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/query-parameter-has-wrong-shape', $problem['type']);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $given = $metadata['given'];
        self::assertIsArray($given);
        self::assertSame('currency[]', $given['parameter']);
        self::assertArrayNotHasKey('value', $given);

        $expected = $metadata['expected'];
        self::assertIsArray($expected);
        self::assertSame('currency', $expected['parameter']);
        self::assertSame(['currency'], $expected['allowed']);
    }

    /**
     * PHP keeps only the last `currency`, so this answered in EUR's terms for a client that
     * also asked for CZK. Refused before the lookup, like every other malformed parameter.
     */
    #[Test]
    public function a_repeated_currency_is_refused(): void
    {
        $uris = [
            '/products/1560?currency=CZK&currency=EUR',
            '/products/9999?currency=CZK&currency=CZK',
            // A nameless key is lost input too, but listed after the repeat.
            '/products/1560?currency=CZK&currency=EUR&=x',
        ];

        foreach ($uris as $uri) {
            $this->client->request('GET', $uri);

            self::assertSame(400, $this->client->getResponse()->getStatusCode(), $uri);

            $problem = ResponseBody::json($this->client->getResponse());

            self::assertSame('/errors/query-parameter-repeated', $problem['type'], $uri);

            $metadata = $problem['metadata'];
            self::assertIsArray($metadata);
            self::assertSame(['parameter' => 'currency'], $metadata['given'], $uri);
        }
    }

    /**
     * PHP deleted every `currency` at the deep key, so that key is the problem to name; the
     * repeat is refused once it is gone.
     */
    #[Test]
    public function a_key_nested_too_deep_is_named_rather_than_a_repeat_around_it(): void
    {
        $deep = 'currency' . \str_repeat('[]', 65);

        $this->client->request('GET', \sprintf('/products/1560?currency=CZK&currency=EUR&%s=x', $deep));

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());
        self::assertSame('/errors/query-parameter-has-wrong-shape', $problem['type']);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);
        self::assertSame(['parameter' => $deep], $metadata['given']);
    }

    /**
     * Before the lookup, for the reason the unknown-name check already is: a malformed
     * request is malformed whether or not the product exists, and answering 404 first would
     * tell a client its syntax mistake was a missing product.
     */
    #[Test]
    public function a_value_of_the_wrong_shape_is_refused_before_the_product_is_looked_up(): void
    {
        $this->client->request('GET', '/products/9999?currency[]=CZK');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            '/errors/query-parameter-has-wrong-shape',
            ResponseBody::json($this->client->getResponse())['type'],
        );
    }

    /**
     * An unknown name stays unknown whatever syntax carried it — its remedy is a different
     * name, not a different spelling.
     */
    #[Test]
    public function an_unknown_name_in_bracket_syntax_is_still_an_unknown_parameter(): void
    {
        foreach (['nonsense[]=x' => 'nonsense[]', 'nonsense[foo]=x' => 'nonsense[foo]'] as $query => $spelling) {
            $this->client->request('GET', '/products/1560?' . $query);

            self::assertSame(400, $this->client->getResponse()->getStatusCode(), $query);

            $problem = ResponseBody::json($this->client->getResponse());

            self::assertSame('/errors/query-parameter-unknown', $problem['type'], $query);

            $metadata = $problem['metadata'];
            self::assertIsArray($metadata);

            $given = $metadata['given'];
            self::assertIsArray($given);
            // The spelling the client used, through the shared rule rather than this
            // endpoint's own copy of it — the two had already begun to disagree.
            self::assertSame($spelling, $given['parameter'], $query);
        }
    }

    /**
     * The documentation has its own format list, separate from the resource formats — so
     * narrowing one silently broke the other once already. This asserts the generated
     * OpenAPI stays reachable and actually describes the catalogue.
     */
    #[Test]
    public function it_documents_itself(): void
    {
        $this->client->request('GET', '/openapi.json');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $documentation = ResponseBody::json($this->client->getResponse());

        self::assertArrayHasKey('/products/{code}', $documentation['paths']);
        self::assertArrayHasKey('Product', $documentation['components']['schemas']);
    }

    /**
     * The provider reads a currency parameter, negotiates a locale and can answer 406 —
     * none of which API Platform can infer, because it cannot see inside a provider. So
     * these are declared by hand on the operation, and asserted here: documentation that
     * silently stops matching the code is worse than none.
     */
    #[Test]
    public function it_documents_what_the_provider_does_that_metadata_cannot_infer(): void
    {
        $this->client->request('GET', '/openapi.json');

        $operation = ResponseBody::json($this->client->getResponse())
            ['paths']['/products/{code}']['get'];

        $parameters = \array_column($operation['parameters'], 'in', 'name');

        self::assertSame('query', $parameters['currency'] ?? null);
        self::assertSame('header', $parameters['Accept-Language'] ?? null);
        self::assertArrayHasKey('406', $operation['responses']);
    }
}
