<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api;

use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameterRegistry;
use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Stock\Availability\Availability;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

class ProductCollectionEndpointTest extends WorkerModeWebTestCase
{
    /**
     * How many products setUp() persists. Named because three assertions depend on it and
     * none of them is about the number — adding a fixture should not mean hunting literals.
     */
    private const int CATALOGUE_SIZE = 6;

    /**
     * What each product costs, in minor units.
     *
     * Named rather than written into the assertions, so a band's expected members can be
     * derived from the prices instead of restated — a literal list would keep passing after
     * a price changed underneath it, asserting nothing.
     */
    private const array PRICES = [
        '1001' => 20000,
        '1002' => 35000,
        '1003' => 47000,
        '1004' => 59000,
        '1005' => 74000,
    ];

    /**
     * The product given a second, cheaper variant. Its own price is above every band this
     * test files asks for, so a match can only come from the second variant — which is what
     * makes "any variant in range" a claim rather than a coincidence.
     */
    private const string MULTI_VARIANT_CODE = '1005';

    private const int CHEAPEST_VARIANT_PRICE = 9000;

    private const int UNTRANSLATED_PRICE = 62000;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $czech = new Locale('cs', default: true);
        $this->entityManager->persist($czech);
        $this->entityManager->persist(new Locale('pl'));

        // Distinct prices, ascending with the code, so a price filter can actually be told
        // from an unfiltered listing — and so a band's edges land *on* a product rather than
        // between them, which is what makes the inclusive-bound assertions mean something.
        foreach (self::PRICES as $code => $price) {
            // Cast because PHP silently makes a numeric-string array key an int, and a
            // product code is a string — `'1001'` written in the constant arrives as `1001`.
            $code = (string) $code;

            $product = new Product($code, new Money($price, 'CZK'), FixedClock::instant());
            $product->translate('cs', 'Krém ' . $code, 'krem-' . $code, 'Popis.');
            $this->entityManager->persist($product);

            if ($code === self::MULTI_VARIANT_CODE) {
                $twoVariants = $product;
            }
        }

        // A second variant, far below its product's own price. Nothing else in the catalogue
        // has one, and without it the EXISTS-versus-join question cannot fail a test: a join
        // would return this product twice for a band covering both variants, and no
        // single-variant fixture can show that.
        //
        // Held from the loop rather than looked up: nothing has been flushed yet, so a
        // repository query would find nothing. No null check — MULTI_VARIANT_CODE is a key
        // of PRICES, so the loop above always assigned it, and PHPStan proves it.
        $twoVariants->addVariant(new ProductVariant(
            $twoVariants,
            self::MULTI_VARIANT_CODE . '-sample',
            new Money(self::CHEAPEST_VARIANT_PRICE, 'CZK'),
            FixedClock::instant(),
        ));

        // Everything above is translated, in stock and described alike, which is the one
        // case where two assembly paths agree whatever they do. This one varies the fields
        // that are conditional — fallback disclosure, availability, a null description —
        // so that comparing the endpoints can actually fail.
        $untranslated = new Product('1006', new Money(self::UNTRANSLATED_PRICE, 'CZK'), FixedClock::instant());
        $untranslated->translate('cs', 'Liftingový krém', 'liftingovy-krem');
        $untranslated->getDefaultVariant()->setAvailable(false);
        $this->entityManager->persist($untranslated);

        $this->entityManager->flush();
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

    /**
     * The products out of a page body, narrowed to the shape they are known to have.
     *
     * A decoded body is `array<string, mixed>` by construction, so reaching a product's
     * `code` through it is an offset on mixed at every call site. The narrowing belongs
     * where the shape is actually known — the same reasoning as ResponseBody::json(), one
     * level further in — rather than repeated, or waved through per line.
     *
     * @param array<string, string> $server
     *
     * @return list<array<string, mixed>>
     */
    private function productsOf(string $uri, array $server = []): array
    {
        $products = $this->get($uri, $server)['products'] ?? null;

        self::assertIsList($products, 'A page body must carry a list of products.');

        foreach ($products as $product) {
            self::assertIsArray($product);
        }

        /** @var list<array<string, mixed>> $products */
        return $products;
    }

    #[Test]
    public function it_lists_products(): void
    {
        $page = $this->get('/products?sort=code');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(self::CATALOGUE_SIZE, $page['products']);
        self::assertSame('1001', $page['products'][0]['code']);
    }

    /**
     * The success-path counterpart to ErrorContractTest's
     * both_endpoints_refuse_an_unpriced_currency_identically, and the guard the presenter
     * was extracted to make possible: the two endpoints must describe a product the same
     * way, field for field, or a client cannot rely on either.
     *
     * Compared across products that differ in the *conditional* members, not just a
     * fully-translated one — those are where a second assembly path drifts. A missing
     * required argument crashes loudly; a fallback map built over a different field list
     * or an availability resolved through a different call answers 200 and is wrong.
     */
    #[Test]
    public function each_listed_product_carries_the_same_fields_as_the_detail_endpoint(): void
    {
        // Polish asks for a locale only one product has, so the same request produces a
        // fallback for some products and not others.
        $polish = ['HTTP_ACCEPT_LANGUAGE' => 'pl'];

        foreach ([[], $polish] as $server) {
            $listed = $this->productsOf('/products?sort=code&limit=100', $server);

            self::assertNotSame([], $listed);

            foreach ($listed as $product) {
                $code = $product['code'];
                self::assertIsString($code);

                self::assertSame($this->get('/products/' . $code, $server), $product, $code);
            }
        }
    }

    /**
     * Asserted separately from the comparison above, which would still pass if both
     * endpoints omitted a member: it holds them to the shape as well as to each other.
     */
    #[Test]
    public function the_listed_and_detailed_forms_of_a_fallen_back_product_agree_on_the_fallback(): void
    {
        $polish = ['HTTP_ACCEPT_LANGUAGE' => 'pl'];

        $listed = \array_column($this->productsOf('/products?sort=code&limit=100', $polish), null, 'code')['1006'];

        $fallback = $listed['fallback'];
        self::assertIsArray($fallback);

        self::assertSame('cs', $fallback['name']);
        self::assertSame('out_of_stock', $listed['availability']);
        self::assertSame($this->get('/products/1006', $polish), $listed);
    }

    #[Test]
    public function it_does_not_count_unless_asked(): void
    {
        $page = $this->get('/products');

        self::assertArrayNotHasKey('total', $page);
        self::assertArrayNotHasKey('totalIsExact', $page, 'a claim about a number that was not produced');
    }

    #[Test]
    public function it_counts_the_whole_collection_when_asked(): void
    {
        $page = $this->get('/products?limit=2&countMode=exact');

        self::assertCount(2, $page['products']);
        self::assertSame(self::CATALOGUE_SIZE, $page['total']);
    }

    /**
     * A total never travels without saying how much to trust it.
     *
     * Published while it is still always true, because the day something caps or estimates a
     * count, a client that learned to read `total` as a plain number cannot tell. Asserted as
     * a *pairing* rather than for its value: what must hold forever is that the two members
     * appear and vanish together, not that the flag is currently true.
     */
    #[Test]
    public function a_total_always_says_whether_it_is_exact(): void
    {
        foreach (['exact', 'estimate'] as $mode) {
            $page = $this->get(\sprintf('/products?limit=2&countMode=%s', $mode));

            self::assertArrayHasKey('total', $page, $mode);
            self::assertArrayHasKey('totalIsExact', $page, $mode);
            self::assertIsBool($page['totalIsExact'], $mode);
        }
    }

    /**
     * `estimate` runs a real COUNT today — at this size a planner estimate would be less
     * accurate for no gain — so it answers precisely and says so. The mode a client asked for
     * is therefore not what tells it whether the number is exact; the flag is.
     */
    #[Test]
    public function an_estimate_that_happens_to_be_precise_says_it_is_exact(): void
    {
        $page = $this->get('/products?limit=2&countMode=estimate');

        self::assertSame(self::CATALOGUE_SIZE, $page['total']);
        self::assertTrue($page['totalIsExact']);
    }

    #[Test]
    public function it_offers_a_cursor_while_products_remain(): void
    {
        $page = $this->get('/products?limit=2');

        self::assertNotNull($page['next'] ?? null);
    }

    #[Test]
    public function the_last_page_offers_no_cursor(): void
    {
        $page = $this->get('/products?limit=100');

        self::assertArrayNotHasKey('next', $page);
    }

    /**
     * Walks the whole collection two at a time. The property that matters is not that
     * paging works but that it is *complete and disjoint* — every product exactly once.
     */
    #[Test]
    public function following_cursors_visits_every_product_exactly_once(): void
    {
        $seen = [];
        $uri = '/products?limit=2';

        for ($page = 0; $page < 10; ++$page) {
            $response = $this->get($uri);

            foreach ($response['products'] as $product) {
                $seen[] = $product['code'];
            }

            if (($response['next'] ?? null) === null) {
                break;
            }

            $uri = '/products?limit=2&after=' . \urlencode($response['next']);
        }

        self::assertSame(['1001', '1002', '1003', '1004', '1005', '1006'], $seen);
    }

    /**
     * The failure keyset pagination exists to prevent. With OFFSET, inserting a product
     * that sorts before the current position shifts every later page by one — the client
     * silently never sees one product, and sees another twice.
     */
    #[Test]
    public function a_product_inserted_while_paging_does_not_shift_the_following_pages(): void
    {
        $first = $this->get('/products?limit=2&sort=code');

        $inserted = new Product('1000', new Money(47000, 'CZK'), FixedClock::instant());
        $inserted->translate('cs', 'Vsunutý krém', 'vsunuty-krem', 'Popis.');
        $this->entityManager->persist($inserted);
        $this->entityManager->flush();

        $second = $this->get('/products?limit=2&sort=code&after=' . \urlencode($first['next']));

        $codes = \array_column($second['products'], 'code');

        self::assertSame(['1003', '1004'], $codes, 'The page after the cursor must not repeat or skip.');
    }

    #[Test]
    public function it_sorts_descending_when_asked(): void
    {
        $page = $this->get('/products?sort=code&direction=desc');

        self::assertSame(['1006', '1005', '1004', '1003', '1002', '1001'], \array_column($page['products'], 'code'));
    }

    /**
     * `direction` is validated whether or not a field was named, so a *valid* value has to
     * take effect as well. It used to be read, accepted and then dropped unless `sort` was
     * given too — a 200 in ascending order, with nothing telling the client its parameter
     * did nothing. The same silent-wrong-answer the endpoint refuses for `?limit=5000`,
     * reached from the accepted side rather than the refused one.
     *
     * Every fixture shares one creation instant, so the default `createdAt` sort is decided
     * entirely by the `code` tiebreaker — which is what makes the expected order a fact
     * about the direction rather than about the clock.
     */
    #[Test]
    public function a_direction_given_without_a_sort_field_orders_the_default_sort(): void
    {
        $ascending = \array_column($this->productsOf('/products'), 'code');
        $descending = \array_column($this->productsOf('/products?direction=desc'), 'code');

        self::assertSame(['1001', '1002', '1003', '1004', '1005', '1006'], $ascending);
        self::assertSame(['1006', '1005', '1004', '1003', '1002', '1001'], $descending);
    }

    /**
     * The direction acting on `createdAt` itself, rather than only on the `code` tiebreaker
     * that decides the order while every fixture shares one instant. Without a distinct
     * timestamp anywhere, the whole default-sort suite would pass against an implementation
     * that ordered by `code` alone — so this is what makes the field under test the
     * documented one.
     *
     * The three are timestamped *against* their code order, newest carrying the lowest code,
     * so ordering by `createdAt` and ordering by `code` disagree and neither can stand in for
     * the other. All three are later than the shared fixture instant, which is what puts them
     * at the tail of an ascending page and the head of a descending one.
     */
    #[Test]
    public function a_direction_with_no_sort_field_orders_by_created_at_itself(): void
    {
        $newestFirstByCode = [
            '9001' => '2026-05-01 10:00:00',
            '9002' => '2026-04-01 10:00:00',
            '9003' => '2026-03-01 10:00:00',
        ];

        foreach ($newestFirstByCode as $code => $createdAt) {
            $product = new Product(
                (string) $code,
                new Money(11000, 'CZK'),
                new \DateTimeImmutable($createdAt, new \DateTimeZone('UTC')),
            );
            $product->translate('cs', 'Krém ' . $code, 'krem-' . $code, 'Popis.');
            $this->entityManager->persist($product);
        }

        $this->entityManager->flush();

        $ascending = \array_column($this->productsOf('/products?limit=100'), 'code');
        $descending = \array_column($this->productsOf('/products?limit=100&direction=desc'), 'code');

        self::assertSame(
            ['9003', '9002', '9001'],
            \array_slice($ascending, -3),
            'Ascending must end oldest-to-newest, which is the reverse of these codes.',
        );
        self::assertSame(
            ['9001', '9002', '9003'],
            \array_slice($descending, 0, 3),
            'Descending must start newest-to-oldest, which is the reverse of ascending.',
        );
    }

    /**
     * The two spellings of one question. `createdAt` is the published default, so naming it
     * explicitly must not change the answer — and the bug was exactly that it did, the
     * direction reaching the source only through the branch an explicit field opened.
     */
    #[Test]
    public function naming_the_default_sort_field_answers_as_omitting_it_does(): void
    {
        foreach (['asc', 'desc'] as $direction) {
            self::assertSame(
                \array_column($this->productsOf('/products?direction=' . $direction), 'code'),
                \array_column($this->productsOf('/products?sort=createdAt&direction=' . $direction), 'code'),
                \sprintf('direction=%s must mean the same with and without the default field named.', $direction),
            );
        }
    }

    /**
     * Paging follows the order the first page asked for. Asserted separately because the
     * cursor is built from the sorting the source actually used, so a direction dropped
     * before it reached the criteria would walk the pages the other way while the first
     * page looked right.
     */
    #[Test]
    public function paging_follows_a_direction_given_without_a_sort_field(): void
    {
        $walked = [];
        $uri = '/products?limit=2&direction=desc';

        for ($page = 0; $page < 10; ++$page) {
            // Through productsOf(), so walking a page costs no offset on mixed — and the
            // cursor is then read from the very response it parsed, rather than by asking
            // for the same page a second time.
            $walked = [...$walked, ...\array_column($this->productsOf($uri), 'code')];

            $next = ResponseBody::json($this->client->getResponse())['next'] ?? null;

            if ($next === null) {
                break;
            }

            self::assertIsString($next);

            $uri = '/products?limit=2&direction=desc&after=' . \urlencode($next);
        }

        self::assertSame(['1006', '1005', '1004', '1003', '1002', '1001'], $walked);
    }

    /**
     * A direction that changes nothing about the order still changes the criteria, because
     * the two are one question: `?direction=asc` and no direction at all must be the same
     * request, down to the sorting a cache key would fold in. Stating the default rather
     * than branching on whether the client typed it is what makes that true — a branch on
     * the raw string would give one question two keys.
     */
    #[Test]
    public function an_explicit_ascending_direction_answers_as_no_direction_does(): void
    {
        self::assertSame(
            \array_column($this->productsOf('/products'), 'code'),
            \array_column($this->productsOf('/products?direction=asc'), 'code'),
        );
    }

    /**
     * Silently ignoring an unknown sort would return the catalogue in some other order and
     * look like it worked.
     */
    #[Test]
    public function an_unknown_sort_field_is_refused(): void
    {
        $this->client->request('GET', '/products?sort=price');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    /**
     * `0` is an unknown sort field like any other, and the reason it gets its own test is
     * that it is the one unknown field a falsy check reads as "none given". Substituting the
     * default for it would answer 200 in `createdAt` order for a field the client named and
     * we do not have — the same accepted-then-dropped failure this endpoint refuses, reached
     * through the value rather than the parameter name.
     */
    #[Test]
    public function a_falsy_sort_field_is_refused_rather_than_replaced_by_the_default(): void
    {
        $this->client->request('GET', '/products?sort=0');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function a_malformed_cursor_is_refused_rather_than_ignored(): void
    {
        $this->client->request('GET', '/products?after=not-a-cursor');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The one ordering change a client can make over HTTP today without changing how many
     * values a cursor holds. It used to answer 200 and resume backwards — a coherent page,
     * and not the one the cursor came from.
     */
    #[Test]
    public function a_cursor_is_refused_after_the_direction_is_flipped(): void
    {
        $first = $this->get('/products?limit=2&sort=code');

        self::assertIsString($first['next']);

        $this->client->request('GET', '/products?limit=2&sort=code&direction=desc&after=' . \urlencode($first['next']));

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            '/errors/cursor-unreadable',
            ResponseBody::json($this->client->getResponse())['type'],
        );
    }

    /**
     * The same crossing on the ordering a client gets without naming a field. That shape was
     * immune while a request naming no `sort` could only ever be ascending; applying
     * `direction` to the default field brought the commonest ordering of all into reach.
     */
    #[Test]
    public function a_default_ordering_cursor_is_refused_after_the_direction_is_flipped(): void
    {
        $first = $this->get('/products?limit=2');

        self::assertIsString($first['next']);

        $this->client->request('GET', '/products?limit=2&direction=desc&after=' . \urlencode($first['next']));

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    /**
     * Clamping instead would hand back 100 products to a client that asked for 5000, which
     * looks like the entire collection.
     */
    #[Test]
    public function a_limit_beyond_the_maximum_is_refused_rather_than_clamped(): void
    {
        $this->client->request('GET', '/products?limit=5000');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    /**
     * A malformed `limit` used to escape this endpoint's vocabulary entirely: `getInt()`
     * throws before the range check can build a `QueryParameterInvalid`, so the client got
     * the framework's generic `bad-request` with an empty `metadata` and a `detail` naming a
     * PHP filter flag. The status was right and the remedy was missing — the endpoint
     * validated a price bound more carefully than its own page size.
     */
    #[Test]
    public function a_limit_that_is_not_a_whole_number_is_refused_in_this_endpoint_s_vocabulary(): void
    {
        foreach (['abc', '5.9', '10abc', '1e2', '-1', ' 5', '+5'] as $malformed) {
            $this->client->request('GET', '/products?limit=' . \urlencode($malformed));

            self::assertSame(
                400,
                $this->client->getResponse()->getStatusCode(),
                \sprintf('"%s" is not a whole number.', $malformed),
            );

            $problem = ResponseBody::json($this->client->getResponse());
            self::assertSame('/errors/query-parameter-invalid', $problem['type'], $malformed);

            $metadata = $problem['metadata'];
            self::assertIsArray($metadata);

            $given = $metadata['given'];
            self::assertIsArray($given);
            self::assertSame('limit', $given['parameter'], $malformed);
            self::assertSame($malformed, $given['value'], 'A client must see back exactly what it sent.');

            $expected = $metadata['expected'];
            self::assertIsArray($expected);
            self::assertSame(1, $expected['minimum'], 'The remedy is the accepted range.');
            self::assertSame(100, $expected['maximum'], $malformed);
        }
    }

    /**
     * What a client sends for a control it has not set. Refusing it told the client about a
     * filter flag; it has expressed no page size, so it gets the default one.
     */
    #[Test]
    public function an_empty_limit_means_the_default_page_size(): void
    {
        $page = $this->get('/products?limit=');

        self::assertNotEmpty($page['products'], 'An unset control is not a mistake.');
    }

    /**
     * A leading zero is the same value spelled twice, and `limit` refuses it for the reason
     * `priceMin` does: a parameter with no canonical form is a silent source of two cache
     * entries for one question.
     */
    #[Test]
    public function a_limit_carrying_leading_zeros_is_refused(): void
    {
        $this->client->request('GET', '/products?limit=005');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());
        self::assertSame('/errors/query-parameter-invalid', $problem['type']);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $given = $metadata['given'];
        self::assertIsArray($given);
        self::assertSame('005', $given['value'], 'A client must see back exactly what it sent.');
    }

    /**
     * `ctype_digit` is happy with a number no int can hold, and `(int)` then saturates to
     * `PHP_INT_MAX` rather than erroring — which would be reported as a limit of
     * 9223372036854775807, a number the client never sent.
     */
    #[Test]
    public function a_limit_larger_than_any_integer_is_reported_as_the_value_sent(): void
    {
        $this->client->request('GET', '/products?limit=99999999999999999999999');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());
        self::assertSame('/errors/query-parameter-invalid', $problem['type']);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $given = $metadata['given'];
        self::assertIsArray($given);
        self::assertSame(
            '99999999999999999999999',
            $given['value'],
            'Saturating to PHP_INT_MAX would report a number nobody sent.',
        );

        $expected = $metadata['expected'];
        self::assertIsArray($expected);
        self::assertSame(
            Criteria::MAXIMUM_LIMIT,
            $expected['maximum'],
            'The remedy is the bound the client can satisfy, not the one PHP\'s arithmetic hit.',
        );
    }

    /**
     * The collecting the endpoint does for every other parameter, which a malformed `limit`
     * used to escape: `getInt()` threw where the others merely record a problem, so the
     * request ended before `countMode` was ever read and the client heard about one mistake
     * of the two it made — a round trip per mistake, which is what collecting exists to
     * prevent.
     */
    #[Test]
    public function a_malformed_limit_is_reported_beside_the_other_failures(): void
    {
        $this->client->request('GET', '/products?limit=abc&countMode=maybe');

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/request-has-several-problems', $problem['type']);

        $errors = $problem['errors'];
        self::assertIsArray($errors);

        $parameters = [];

        foreach ($errors as $error) {
            self::assertIsArray($error);
            $metadata = $error['metadata'];
            self::assertIsArray($metadata);
            $given = $metadata['given'];
            self::assertIsArray($given);
            $parameters[] = $given['parameter'];
        }

        // Canonicalised: `errors` is a set of distinct failures, and nothing publishes an
        // order for it. Pinning the order here would fail on a reordering of the reads in
        // criteriaFrom() that no client could observe.
        self::assertEqualsCanonicalizing(['limit', 'countMode'], $parameters);
    }

    #[Test]
    public function an_unpriced_currency_is_refused_rather_than_converted(): void
    {
        $this->client->request('GET', '/products?currency=EUR');

        self::assertSame(406, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function listed_products_disclose_their_locale_fallback(): void
    {
        $page = $this->get('/products?limit=1&sort=code', ['HTTP_ACCEPT_LANGUAGE' => 'pl']);

        self::assertSame('cs', $page['products'][0]['fallback']['name']);
    }

    /**
     * The filter's whole point: a page of only what the client asked for, rather than a page
     * the storefront has to thin out afterwards — which is what breaks paging, since a page
     * of 30 then renders as 22.
     */
    #[Test]
    public function it_keeps_only_products_in_the_requested_availability(): void
    {
        $codes = \array_column($this->productsOf('/products?sort=code&availability[]=in_stock'), 'code');

        self::assertSame(['1001', '1002', '1003', '1004', '1005'], $codes);
    }

    #[Test]
    public function it_filters_to_the_other_state_just_as_well(): void
    {
        $codes = \array_column($this->productsOf('/products?sort=code&availability[]=out_of_stock'), 'code');

        self::assertSame(['1006'], $codes);
    }

    /**
     * Several states are a union, not an intersection — ticking two boxes of one facet
     * widens the result set. An intersection would be unsatisfiable here, since no variant
     * is in two states at once, so this fails loudly if the semantic is ever inverted.
     */
    #[Test]
    public function several_requested_states_are_a_union(): void
    {
        $codes = \array_column(
            $this->productsOf('/products?sort=code&availability[]=in_stock&availability[]=out_of_stock'),
            'code',
        );

        self::assertSame(['1001', '1002', '1003', '1004', '1005', '1006'], $codes);
    }

    /**
     * A default that hides rows is a trap for exports and integrations, which never think to
     * ask for what they are not being shown. Asserted rather than assumed: the day someone
     * makes sellable-only the default, this is the test that says the contract changed.
     */
    #[Test]
    public function it_filters_nothing_unless_asked(): void
    {
        $codes = \array_column($this->productsOf('/products?sort=code'), 'code');

        self::assertContains('1006', $codes, 'An unfiltered listing must still carry what is not sellable.');
        self::assertCount(self::CATALOGUE_SIZE, $codes);
    }

    /**
     * The count has to count *filtered* rows, or a client paging a filtered catalogue is
     * told how far to go by a number about a different result set.
     */
    #[Test]
    public function a_count_counts_only_what_the_filter_kept(): void
    {
        $page = $this->get('/products?limit=2&countMode=exact&availability[]=in_stock');

        self::assertSame(self::CATALOGUE_SIZE - 1, $page['total']);
        self::assertTrue($page['totalIsExact']);
    }

    /**
     * The filter and the cursor together, which is where the two most easily disagree: a
     * cursor carries the ordering, and a filter dropped on the second request would quietly
     * widen the walk mid-page.
     *
     * The property asserted is the same one unfiltered paging has — every matching product
     * exactly once, and nothing that does not match.
     */
    #[Test]
    public function paging_a_filtered_listing_visits_every_match_exactly_once(): void
    {
        $seen = [];
        $uri = '/products?limit=2&sort=code&availability[]=in_stock';

        for ($page = 0; $page < 10; ++$page) {
            $response = $this->get($uri);

            $products = $response['products'];
            self::assertIsList($products);

            foreach ($products as $product) {
                self::assertIsArray($product);
                $seen[] = $product['code'];
            }

            if (($response['next'] ?? null) === null) {
                break;
            }

            $next = $response['next'];
            self::assertIsString($next);

            $uri = '/products?limit=2&sort=code&availability[]=in_stock&after=' . \urlencode($next);
        }

        self::assertSame(['1001', '1002', '1003', '1004', '1005'], $seen);
    }

    /**
     * Silently ignoring it would answer with the whole catalogue and a 200 — the request
     * looking answered while the question was dropped, which is what this API refuses
     * everywhere else.
     */
    #[Test]
    public function an_unknown_availability_state_is_refused(): void
    {
        $this->client->request('GET', '/products?availability[]=maybe');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/query-parameter-invalid', $problem['type']);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $given = $metadata['given'];
        self::assertIsArray($given);
        self::assertSame('availability[]', $given['parameter']);
        self::assertSame('maybe', $given['value']);

        $expected = $metadata['expected'];
        self::assertIsArray($expected);
        self::assertSame(
            ['in_stock', 'out_of_stock', 'on_backorder', 'pre_order'],
            $expected['allowed'],
            'A client correcting a typo must be told every state it may ask for.',
        );
    }

    /**
     * One bad state among good ones is still a refusal. Accepting the rest would answer a
     * narrower question than the client asked, with no way for it to notice.
     */
    #[Test]
    public function one_unknown_state_refuses_the_whole_filter(): void
    {
        $this->client->request('GET', '/products?availability[]=in_stock&availability[]=nonsense');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    /**
     * An empty member is what a client's own loop produces from a blank input, and it names
     * no state. Skipped rather than refused, so a request that also names a real state is a
     * well-formed question — and because the problem it would publish points at an empty
     * string, telling a client that highlights `given.value` to highlight nothing.
     */
    #[Test]
    public function an_empty_member_is_not_a_mistake(): void
    {
        $codes = \array_column(
            $this->productsOf('/products?sort=code&availability[]=in_stock&availability[]='),
            'code',
        );

        self::assertNotSame([], $codes);
        self::assertContains('1001', $codes);
    }

    /**
     * Empty members alone constrain nothing, rather than reporting one mistake once per
     * member: `errors` is reserved for genuinely distinct failures, and two byte-identical
     * members would tell a client there were two independent things to fix while giving it no
     * way to tell them apart.
     */
    #[Test]
    public function empty_members_alone_filter_nothing(): void
    {
        $page = $this->get('/products?availability[]=&availability[]=&countMode=exact');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(self::CATALOGUE_SIZE, $page['total'], 'Empty members constrain nothing.');
    }

    /**
     * A state the flag resolver never returns is still a *valid* thing to ask for: the four
     * cases are published so a client written today keeps working when the stock ledger
     * starts producing them. So this is an empty page, not a 400.
     */
    #[Test]
    public function a_state_nothing_is_in_yet_is_an_empty_page_not_a_refusal(): void
    {
        $page = $this->get('/products?availability[]=pre_order&countMode=exact');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $page['products']);
        self::assertSame(0, $page['total']);
    }
    /**
     * A band with both bounds, which is the case a storefront's two inputs produce.
     *
     * Derived from PRICES rather than written as a literal list, so the assertion keeps
     * meaning what it says if a fixture price moves — a hard-coded list would go on passing
     * while testing a band it no longer describes.
     */
    #[Test]
    public function it_keeps_only_products_priced_within_the_band(): void
    {
        $codes = \array_column($this->productsOf('/products?sort=code&priceMin=30000&priceMax=60000'), 'code');

        self::assertSame(
            $this->codesPricedBetween(30000, 60000),
            $codes,
        );
        self::assertNotContains('1001', $codes, 'A product below the band must not be kept.');
        self::assertNotContains('1006', $codes, 'A product above the band must not be kept.');
    }

    /**
     * Both bounds are inclusive, which is the surprising half of `Range` and the one a band
     * boundary depends on: 300-600 and 600-900 rendered side by side must not drop whatever
     * costs exactly 600.
     *
     * A band of one price is the sharpest form of that — it is empty under either bound
     * being exclusive, and cannot be empty under both being inclusive.
     */
    #[Test]
    public function both_bounds_include_a_product_priced_exactly_on_them(): void
    {
        $exact = self::PRICES['1003'];

        $codes = \array_column(
            $this->productsOf(\sprintf('/products?sort=code&priceMin=%d&priceMax=%d', $exact, $exact)),
            'code',
        );

        self::assertSame(['1003'], $codes);
    }

    /**
     * Min alone, which is what `Range::atLeast()` exists for — a client that typed only the
     * left-hand box is asking an open-ended question, not a malformed one.
     */
    #[Test]
    public function a_minimum_alone_is_an_open_ended_band(): void
    {
        $codes = \array_column($this->productsOf('/products?sort=code&priceMin=59000'), 'code');

        self::assertSame(['1004', '1005', '1006'], $codes);
    }

    #[Test]
    public function a_maximum_alone_is_an_open_ended_band(): void
    {
        $codes = \array_column($this->productsOf('/products?sort=code&priceMax=35000'), 'code');

        // 1005 costs more than this, and is kept by its second variant alone.
        self::assertSame(['1001', '1002', '1005'], $codes);
    }

    /**
     * The multi-variant semantic, stated as the shopper's reading of it: a product is
     * "under 350" when there is something on it they can buy for under 350, whatever else it
     * also sells.
     */
    #[Test]
    public function a_product_matches_when_any_of_its_variants_does(): void
    {
        $codes = \array_column($this->productsOf('/products?sort=code&priceMax=10000'), 'code');

        self::assertSame(
            [self::MULTI_VARIANT_CODE],
            $codes,
            'Only the cheap second variant is in this band, and its product must be kept for it.',
        );
    }

    /**
     * The failure a join produces and `EXISTS` does not: a band covering both of one
     * product's variants returns it twice, once per matching row.
     *
     * Asserted on the page *and* on the count, because they are built by two query paths
     * that could each duplicate independently — a de-duplicated page over a doubled total
     * still tells a client to page further than there is anything to see.
     */
    #[Test]
    public function a_product_whose_variants_both_match_appears_once(): void
    {
        $band = \sprintf(
            '/products?sort=code&countMode=exact&priceMin=%d&priceMax=%d',
            self::CHEAPEST_VARIANT_PRICE,
            self::PRICES[self::MULTI_VARIANT_CODE],
        );

        $page = $this->get($band);

        $codes = [];

        foreach ($this->productsOf($band) as $product) {
            $code = $product['code'];
            self::assertIsString($code);

            $codes[] = $code;
        }

        self::assertSame(
            \array_values(\array_unique($codes)),
            $codes,
            'A product with two variants in the band must not be listed twice.',
        );
        self::assertCount(1, \array_keys($codes, self::MULTI_VARIANT_CODE, true));
        self::assertSame(\count($codes), $page['total'], 'An exact count must not count a product twice either.');
    }

    /**
     * Bounds are minor units of the *requested* currency, and the projection holds one row
     * per currency — so the coordinate is what stops 500 CZK being compared against euro
     * numbers. Asserted through a band that covers the whole catalogue in CZK: it keeps
     * everything there, so anything less than everything means the bound was read somewhere
     * else.
     */
    #[Test]
    public function a_band_is_read_in_the_requested_currency(): void
    {
        $codes = \array_column(
            $this->productsOf('/products?sort=code&priceMin=1&priceMax=99999999&currency=CZK'),
            'code',
        );

        self::assertCount(self::CATALOGUE_SIZE, $codes);
    }

    /**
     * A band in a currency the shop does not price in is refused, not answered with an empty
     * page — and this is the case a price filter could quietly break.
     *
     * `/products?currency=EUR` already 406s, but that refusal comes from the *presenter*,
     * which only ever runs over products the filter kept. An unpriced currency has no
     * projection rows, so a band in it matches nothing, presents nothing, and would have
     * answered 200 with an empty catalogue — turning a clear "we do not price in EUR" into
     * "nothing costs that" simply because the client also named a price. The two must agree.
     */
    #[Test]
    public function a_band_in_an_unpriced_currency_is_refused_rather_than_answered_empty(): void
    {
        $this->client->request('GET', '/products?priceMin=1&priceMax=99999999&currency=EUR');

        self::assertSame(406, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/currency-not-priced', $problem['type']);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $given = $metadata['given'];
        self::assertIsArray($given);
        self::assertSame('currency', $given['parameter']);
        self::assertSame('EUR', $given['value']);
    }

    /**
     * The same refusal an unfiltered listing gives, so adding a bound cannot change which
     * problem a client is told about. Compared field for field rather than by status alone:
     * both being 406 while one published a different `type` is exactly the divergence this
     * API's own content negotiation was rewritten to stop.
     */
    #[Test]
    public function a_banded_and_an_unbanded_listing_refuse_a_currency_identically(): void
    {
        $this->client->request('GET', '/products?currency=EUR');
        $unbanded = ResponseBody::json($this->client->getResponse());

        $this->client->request('GET', '/products?currency=EUR&priceMax=50000');
        $banded = ResponseBody::json($this->client->getResponse());

        self::assertSame($unbanded['type'], $banded['type']);
        self::assertSame($unbanded['status'], $banded['status']);
        self::assertSame($unbanded['metadata'], $banded['metadata']);
    }

    /**
     * Silently swapping the bounds would answer a question the client did not ask, and an
     * empty page would read as "nothing costs that" to someone debugging their own slider.
     */
    #[Test]
    public function a_minimum_above_the_maximum_is_refused(): void
    {
        $this->client->request('GET', '/products?priceMin=60000&priceMax=30000');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/query-parameter-invalid', $problem['type']);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $given = $metadata['given'];
        self::assertIsArray($given);
        self::assertSame('priceMin', $given['parameter']);
        self::assertSame(60000, $given['value']);

        $expected = $metadata['expected'];
        self::assertIsArray($expected);
        self::assertSame(30000, $expected['priceMax'], 'A client must be told which bound it collided with.');
    }

    /**
     * The trap `getInt()` sets: it casts, so `priceMax=abc` becomes 0 and filters the
     * catalogue down to nothing free — a 200 with a plausible empty page, which is the
     * silent-acceptance failure this API refuses everywhere else.
     *
     * A decimal is the same mistake wearing a plausible face: `499.99` would truncate to 499
     * and answer about a different price than the one asked for.
     */
    #[Test]
    public function a_bound_that_is_not_a_whole_number_is_refused(): void
    {
        foreach (['abc', '499.99', '-100', '1e3', ' 100'] as $malformed) {
            $this->client->request('GET', '/products?priceMax=' . \urlencode($malformed));

            self::assertSame(
                400,
                $this->client->getResponse()->getStatusCode(),
                \sprintf('"%s" is not a whole number of minor units.', $malformed),
            );

            $problem = ResponseBody::json($this->client->getResponse());
            self::assertSame('/errors/query-parameter-invalid', $problem['type'], $malformed);

            $metadata = $problem['metadata'];
            self::assertIsArray($metadata);

            $given = $metadata['given'];
            self::assertIsArray($given);
            self::assertSame('priceMax', $given['parameter'], $malformed);
            self::assertSame($malformed, $given['value'], 'A client must see back exactly what it sent.');
        }
    }

    /**
     * Two bad bounds are two failures, published together as `errors`. Reporting only the
     * first would cost a client a round trip per mistake — the reasoning every other
     * parameter here already follows.
     */
    #[Test]
    public function both_malformed_bounds_are_reported_together(): void
    {
        $this->client->request('GET', '/products?priceMin=low&priceMax=high');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/request-has-several-problems', $problem['type']);

        $errors = $problem['errors'];
        self::assertIsList($errors);
        self::assertCount(2, $errors);

        $parameters = [];

        foreach ($errors as $error) {
            self::assertIsArray($error);
            $metadata = $error['metadata'];
            self::assertIsArray($metadata);
            $given = $metadata['given'];
            self::assertIsArray($given);
            $parameters[] = $given['parameter'];
        }

        self::assertSame(['priceMin', 'priceMax'], $parameters);
    }

    /**
     * Neither bound sent is not a range at all, and must leave the catalogue whole —
     * `Range::between(null, null)` throws, so a provider building one anyway would 500 on
     * the plainest request there is.
     */
    #[Test]
    public function no_bound_filters_nothing(): void
    {
        $page = $this->get('/products?countMode=exact');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(self::CATALOGUE_SIZE, $page['total']);
    }

    /**
     * The count has to count the banded rows, or a client paging a filtered catalogue is
     * told how far to go by a number about a different result set.
     */
    #[Test]
    public function a_count_counts_only_what_the_band_kept(): void
    {
        $page = $this->get('/products?countMode=exact&priceMin=30000&priceMax=60000');

        self::assertSame(\count($this->codesPricedBetween(30000, 60000)), $page['total']);
        self::assertTrue($page['totalIsExact']);
    }

    /**
     * The band and the cursor together, where the two most easily disagree: a filter dropped
     * on the second request would quietly widen the walk mid-page, and a product would appear
     * that the client's own band excludes.
     */
    #[Test]
    public function paging_a_banded_listing_visits_every_match_exactly_once(): void
    {
        $seen = [];
        $query = 'sort=code&limit=2&priceMin=30000&priceMax=60000';
        $uri = '/products?' . $query;

        for ($page = 0; $page < 10; ++$page) {
            $response = $this->get($uri);

            $products = $response['products'];
            self::assertIsList($products);

            foreach ($products as $product) {
                self::assertIsArray($product);
                $seen[] = $product['code'];
            }

            if (($response['next'] ?? null) === null) {
                break;
            }

            $next = $response['next'];
            self::assertIsString($next);

            $uri = '/products?' . $query . '&after=' . \urlencode($next);
        }

        self::assertSame($this->codesPricedBetween(30000, 60000), $seen);
    }

    /**
     * A band and an availability filter are two independent questions, and each is satisfied
     * by *any* variant — deliberately not necessarily the same one. Two subqueries is what
     * produces that; one constraining both would silently demand a single variant meeting
     * everything.
     */
    #[Test]
    public function a_band_and_an_availability_filter_narrow_together(): void
    {
        $codes = \array_column(
            $this->productsOf('/products?sort=code&priceMin=30000&availability[]=out_of_stock'),
            'code',
        );

        self::assertSame(['1006'], $codes, 'Only the unsellable product is above this bound.');
    }

    /**
     * An inverted band is still reported when something *else* about the request was also
     * wrong — the case that made the check useless in practice.
     *
     * The guard tested the shared problem array, which every other parameter writes into, so
     * a stray `?bogus=1` meant the bounds were never examined at all and the client was told
     * only about `bogus`. It would fix that, resend, and collect a second 400 — one round
     * trip per mistake, which is the whole thing collecting problems exists to prevent.
     */
    #[Test]
    public function an_inverted_band_is_reported_alongside_another_bad_parameter(): void
    {
        $this->client->request('GET', '/products?priceMin=60000&priceMax=30000&bogus=1');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/request-has-several-problems', $problem['type']);

        $errors = $problem['errors'];
        self::assertIsList($errors);

        $types = [];

        foreach ($errors as $error) {
            self::assertIsArray($error);
            $types[] = $error['type'];
        }

        self::assertContains(
            '/errors/query-parameter-invalid',
            $types,
            'The inverted band must be reported even when another parameter also failed.',
        );
        self::assertContains('/errors/query-parameter-unknown', $types);
    }

    /**
     * The unpriced-currency refusal survives an unrelated bad parameter too.
     *
     * Same root cause as the inverted band, one level up: the 406 was only reached once the
     * bounds had parsed, so any 400 hid it and the client learned about its currency only on
     * the following request. A price in a currency this shop cannot price is unanswerable
     * whatever else went wrong, so it is decided first.
     */
    #[Test]
    public function an_unpriced_currency_is_refused_even_when_another_parameter_is_invalid(): void
    {
        $this->client->request('GET', '/products?priceMax=30000&currency=EUR&limit=5000');

        self::assertSame(406, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            '/errors/currency-not-priced',
            ResponseBody::json($this->client->getResponse())['type'],
        );
    }

    /**
     * And it is refused even when the bound itself is malformed: the currency is unanswerable
     * either way, so presence of a bound is what triggers the question, not its validity.
     */
    #[Test]
    public function an_unpriced_currency_is_refused_even_when_the_bound_is_malformed(): void
    {
        $this->client->request('GET', '/products?priceMax=abc&currency=EUR');

        self::assertSame(406, $this->client->getResponse()->getStatusCode());
    }

    /**
     * `ctype_digit` accepts a number no int can hold, and `(int)` then saturates at
     * PHP_INT_MAX rather than overflowing or erroring — so the request quietly became a
     * question about a different number and answered 200 with an empty page.
     */
    #[Test]
    public function a_bound_larger_than_any_price_is_refused(): void
    {
        $this->client->request('GET', '/products?priceMin=99999999999999999999999');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/query-parameter-invalid', $problem['type']);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $given = $metadata['given'];
        self::assertIsArray($given);
        self::assertSame('priceMin', $given['parameter']);
    }

    /**
     * PHP_INT_MAX itself is a valid bound — the check refuses what cannot be held, not what
     * is merely large, and an off-by-one here would refuse a legal value.
     */
    #[Test]
    public function the_largest_holdable_bound_is_accepted(): void
    {
        $this->client->request('GET', '/products?priceMax=' . \PHP_INT_MAX);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /**
     * One spelling per bound. `0050000` and `50000` are the same price, and accepting both
     * leaves a bound with no canonical form — harmless until something keys a cache on it.
     */
    #[Test]
    public function a_bound_with_leading_zeros_is_refused(): void
    {
        $this->client->request('GET', '/products?priceMax=0050000');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            '/errors/query-parameter-invalid',
            ResponseBody::json($this->client->getResponse())['type'],
        );
    }

    /**
     * Zero is a legal bound and is not a leading zero — the canonical spelling of nothing.
     */
    #[Test]
    public function a_zero_bound_is_accepted(): void
    {
        $this->client->request('GET', '/products?priceMin=0');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The inverted-band problem names the other bound by its own parameter, never as
     * `expected.maximum`.
     *
     * That key means "the largest value *this* parameter may take" — it is what `limit`
     * publishes — so putting `priceMax`'s value there tells a client generically rendering
     * "must be at most {maximum}" that the minimum may not exceed 30000, which is not the
     * rule that was broken.
     */
    #[Test]
    public function an_inverted_band_names_the_other_bound_rather_than_calling_it_a_maximum(): void
    {
        $this->client->request('GET', '/products?priceMin=60000&priceMax=30000');

        $metadata = ResponseBody::json($this->client->getResponse())['metadata'];
        self::assertIsArray($metadata);

        $expected = $metadata['expected'];
        self::assertIsArray($expected);

        self::assertSame(30000, $expected['priceMax']);
        self::assertArrayNotHasKey('maximum', $expected, 'The other bound is not a rule about priceMin.');
    }

    /**
     * The documented consequence of matching on any variant: a product kept by a cheap variant
     * still publishes its *default* variant's price, so `price` can sit outside the band.
     *
     * Asserted rather than left implicit because the operation's description now promises
     * exactly this, and the promise is only worth making if something fails when it stops
     * being true — the day variants are published, this test is what says the contract moved.
     */
    #[Test]
    public function a_product_kept_by_a_cheap_variant_still_publishes_its_default_price(): void
    {
        $listed = $this->productsOf('/products?priceMax=10000');

        self::assertCount(1, $listed);
        self::assertSame(self::MULTI_VARIANT_CODE, $listed[0]['code']);
        self::assertSame(
            self::PRICES[self::MULTI_VARIANT_CODE],
            $listed[0]['price'],
            'price is the default variant\'s, not the one that satisfied the band.',
        );
    }

    /**
     * A zero-padded bound is a spelling problem, never a size one.
     *
     * The size check measures the string, so a value padded past nineteen characters was
     * refused as "larger than any price this shop can hold" — told to a client whose number
     * is nought. Canonicalising first is what keeps the diagnosis about the value.
     */
    #[Test]
    public function a_long_zero_padded_bound_is_reported_as_padding_not_as_too_large(): void
    {
        $this->client->request('GET', '/products?priceMin=0000000000000000000000');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        $detail = $problem['detail'];
        self::assertIsString($detail);
        self::assertStringContainsString('leading zeros', $detail);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $expected = $metadata['expected'];
        self::assertIsArray($expected);
        self::assertArrayNotHasKey(
            'maximum',
            $expected,
            'A value of nought is not larger than any price this shop can hold.',
        );
    }

    /**
     * An unknown parameter name is answered before the currency, so hearing about a typo does
     * not depend on whether a price was also sent.
     *
     * The 406 is thrown rather than collected, so once it wins nothing else is reported. That
     * is right for a currency that cannot be served, and wrong against a name we do not
     * recognise: `?priceMax=50000&currency=EUR&bogus=1` said nothing about `bogus` while the
     * same typo without a bound reported it.
     */
    #[Test]
    public function an_unknown_parameter_is_reported_even_beside_an_unpriced_currency(): void
    {
        $this->client->request('GET', '/products?priceMax=50000&currency=EUR&bogus=1');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            '/errors/query-parameter-unknown',
            ResponseBody::json($this->client->getResponse())['type'],
        );

        // The same request without a price bound, which already behaved this way — the two
        // shapes must agree, which is the whole point of the ordering.
        $this->client->request('GET', '/products?currency=EUR&bogus=1');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            '/errors/query-parameter-unknown',
            ResponseBody::json($this->client->getResponse())['type'],
        );
    }

    /**
     * With every parameter name recognised, the unpriced currency still wins over the
     * collected 400s — the property the previous fix established, which the ordering above
     * must not undo.
     */
    #[Test]
    public function an_unpriced_currency_still_precedes_a_merely_invalid_value(): void
    {
        $this->client->request('GET', '/products?priceMax=50000&currency=EUR&limit=5000');

        self::assertSame(406, $this->client->getResponse()->getStatusCode());
    }

    /**
     * A band nothing falls in is an empty page, not a refusal: asking about a price range the
     * catalogue happens not to cover is a perfectly good question with the answer "none".
     */
    #[Test]
    public function a_band_nothing_is_priced_in_is_an_empty_page(): void
    {
        $page = $this->get('/products?countMode=exact&priceMin=1000000&priceMax=2000000');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $page['products']);
        self::assertSame(0, $page['total']);
    }

    /**
     * A list under a single-value name is refused, in this endpoint's own vocabulary rather
     * than the framework's.
     *
     * `ParameterBag::getString()` and `getInt()` throw on a non-scalar value before an
     * endpoint's own validation runs, so this used to answer a bare `bad-request` with empty
     * `metadata` — the right status, naming no remedy, while every other malformed value
     * here publishes the accepted set.
     */
    #[Test]
    public function a_list_under_a_single_value_name_is_refused(): void
    {
        $this->client->request('GET', '/products?limit[]=5');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/query-parameter-has-wrong-shape', $problem['type']);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $given = $metadata['given'];
        self::assertIsArray($given);
        self::assertSame('limit[]', $given['parameter'], 'A client sees back the spelling it used.');
        self::assertArrayNotHasKey(
            'value',
            $given,
            'An array has no scalar form, so publishing one would invent a value the client never sent.',
        );

        $expected = $metadata['expected'];
        self::assertIsArray($expected);
        self::assertSame('limit', $expected['parameter'], 'The remedy is the accepted spelling.');
        self::assertSame($this->acceptedParameters(), $expected['allowed']);
    }

    /**
     * And the mirror image: one value under a `[]` name. Both directions are refused, because
     * a spelling that is merely *preferred* is not a convention — accepting
     * `?availability=in_stock` beside the bracket form would publish one name describing two
     * shapes, and leave a client guessing which the endpoint meant.
     */
    #[Test]
    public function one_value_under_a_multi_value_name_is_refused(): void
    {
        $this->client->request('GET', '/products?availability=in_stock');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/query-parameter-has-wrong-shape', $problem['type']);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $given = $metadata['given'];
        self::assertIsArray($given);
        self::assertSame('availability', $given['parameter'], 'A client sees back the spelling it used.');

        $expected = $metadata['expected'];
        self::assertIsArray($expected);
        self::assertSame(
            'availability[]',
            $expected['parameter'],
            'A client sending one state must be told the name carries brackets.',
        );
    }

    /**
     * Endpoint-wide, not fixed for the parameter that prompted it: the check runs before any
     * value is read, so a parameter declared later inherits it without its author knowing
     * this exists. `limit` is covered deliberately — it goes through `getInt()` rather than
     * `getString()`, and a fix written against one of them would leave the other blunt.
     */
    #[Test]
    public function every_accepted_parameter_refuses_the_shape_it_does_not_take(): void
    {
        foreach ($this->acceptedParameters() as $accepted) {
            // The other spelling of the same parameter, which is the one it must refuse.
            $wrong = \str_ends_with($accepted, '[]')
                ? \substr($accepted, 0, -2)
                : $accepted . '[]';

            $this->client->request('GET', \sprintf('/products?%s=x', $wrong));

            self::assertSame(400, $this->client->getResponse()->getStatusCode(), $wrong);

            $problem = ResponseBody::json($this->client->getResponse());

            self::assertSame('/errors/query-parameter-has-wrong-shape', $problem['type'], $wrong);

            $metadata = $problem['metadata'];
            self::assertIsArray($metadata);

            $expected = $metadata['expected'];
            self::assertIsArray($expected);
            self::assertSame($accepted, $expected['parameter'], $wrong);
        }
    }

    /**
     * An unknown name is unknown whatever shape carried it, and its remedy is a different
     * name rather than a different shape — pointing a client at the smaller of its two
     * mistakes would send it back twice.
     */
    #[Test]
    public function an_unknown_name_in_either_shape_is_still_an_unknown_parameter(): void
    {
        foreach (['nonsense[]=x' => 'nonsense[]', 'nonsense=x' => 'nonsense'] as $query => $spelling) {
            $this->client->request('GET', '/products?' . $query);

            self::assertSame(400, $this->client->getResponse()->getStatusCode(), $query);

            $problem = ResponseBody::json($this->client->getResponse());

            self::assertSame('/errors/query-parameter-unknown', $problem['type'], $query);

            $metadata = $problem['metadata'];
            self::assertIsArray($metadata);

            $given = $metadata['given'];
            self::assertIsArray($given);
            // The spelling the client used, in both shapes: the name is what is unknown, and
            // the brackets are reported back so the accepted set beside it — published in
            // wire spellings — is not read as blaming them.
            self::assertSame($spelling, $given['parameter'], $query);
        }
    }

    /**
     * Collected like every other value failure, so a request with two wrongly shaped parameters is
     * one round trip rather than two.
     */
    #[Test]
    public function several_parameters_of_the_wrong_shape_are_reported_together(): void
    {
        $this->client->request('GET', '/products?availability=in_stock&limit[]=5');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/request-has-several-problems', $problem['type']);

        $errors = $problem['errors'];
        self::assertIsList($errors);

        $parameters = [];

        foreach ($errors as $error) {
            self::assertIsArray($error);
            self::assertSame('/errors/query-parameter-has-wrong-shape', $error['type']);

            $metadata = $error['metadata'];
            self::assertIsArray($metadata);

            $given = $metadata['given'];
            self::assertIsArray($given);
            $parameters[] = $given['parameter'];
        }

        self::assertSame(['availability', 'limit[]'], $parameters);
    }

    /**
     * A malformed name and a malformed shape are two distinct failures, and both are the
     * client's to fix — reporting only one would send it back for the other.
     */
    #[Test]
    public function a_value_of_the_wrong_shape_and_an_unknown_name_are_reported_together(): void
    {
        $this->client->request('GET', '/products?limit[]=5&bogus=1');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/request-has-several-problems', $problem['type']);

        $errors = $problem['errors'];
        self::assertIsList($errors);

        $types = [];

        foreach ($errors as $error) {
            self::assertIsArray($error);
            $types[] = $error['type'];
        }

        self::assertContains('/errors/query-parameter-has-wrong-shape', $types);
        self::assertContains('/errors/query-parameter-unknown', $types);
    }

    /**
     * The cost of refusing to coerce, pinned so a later refactor cannot reverse it quietly.
     *
     * Once anything arrived in the wrong shape, the remaining value checks do not run — so an
     * unrelated bad `limit` in the same request goes unreported and the client hears about it
     * on the next round trip. That is the deliberate trade: reading those values means
     * coercing the wrong shape first, and every problem built from a coerced value describes
     * something nobody sent. Reporting a real mistake late beats reporting an invented one
     * now.
     *
     * An unknown *name* is different and still travels with the shape problem, because
     * recognising a name reads no value.
     */
    #[Test]
    public function a_value_of_the_wrong_shape_defers_the_other_value_checks_but_not_the_name_check(): void
    {
        $this->client->request('GET', '/products?availability=in_stock&limit=5000');

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame(
            '/errors/query-parameter-has-wrong-shape',
            $problem['type'],
            'A value that was never read cannot be reported as invalid.',
        );

        $this->client->request('GET', '/products?availability=in_stock&limit=5000&bogus=1');

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/request-has-several-problems', $problem['type']);

        $errors = $problem['errors'];
        self::assertIsList($errors);

        $types = [];

        foreach ($errors as $error) {
            self::assertIsArray($error);
            $types[] = $error['type'];
        }

        self::assertSame(
            ['/errors/query-parameter-unknown', '/errors/query-parameter-has-wrong-shape'],
            $types,
            'The unknown name is reported beside the shape; the unread limit still is not.',
        );
    }

    /**
     * The shape check runs before any value is read, so a wrongly shaped value is never coerced —
     * which is what stops a second, contradictory problem about a value the client did not
     * send. `?limit[]=5` must not also complain that limit is out of range because the array
     * cast to nought.
     */
    #[Test]
    public function a_value_of_the_wrong_shape_is_not_also_reported_as_an_invalid_value(): void
    {
        $this->client->request('GET', '/products?limit[]=5');

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame(
            '/errors/query-parameter-has-wrong-shape',
            $problem['type'],
            'One mistake is one problem: the value was never read, so there is nothing to report as invalid.',
        );
    }

    /**
     * A keyed array is a third spelling, and refusing it is what makes "one name, one shape"
     * true rather than merely intended.
     *
     * `?availability[foo]=in_stock` parses into an array just as `availability[]=in_stock`
     * does, so a check asking only whether the value *is* an array accepted it — and the
     * endpoint filtered the catalogue, answering 200 to a spelling nothing documents. The
     * scalar direction was refused all along, so this was also an asymmetry: one wrong shape
     * refused, another quietly honoured.
     */
    #[Test]
    public function a_keyed_array_under_a_multi_value_name_is_refused(): void
    {
        foreach (['availability[foo]=in_stock', 'availability[5]=in_stock'] as $query) {
            $this->client->request('GET', '/products?' . $query);

            self::assertSame(400, $this->client->getResponse()->getStatusCode(), $query);

            $problem = ResponseBody::json($this->client->getResponse());

            self::assertSame('/errors/query-parameter-has-wrong-shape', $problem['type'], $query);

            $metadata = $problem['metadata'];
            self::assertIsArray($metadata);

            $expected = $metadata['expected'];
            self::assertIsArray($expected);
            self::assertSame('availability[]', $expected['parameter'], $query);
        }
    }

    /**
     * One malformed parameter is one problem, however many members carried the mistake.
     *
     * Reporting per member published two byte-identical problems for
     * `?availability[][]=x&availability[][]=y` — `errors` is for genuinely distinct failures,
     * and identical members tell a client there are two independent things to fix while
     * giving it no way to tell them apart.
     */
    #[Test]
    public function a_nested_array_is_one_problem_however_many_members_it_has(): void
    {
        $this->client->request('GET', '/products?availability[][]=x&availability[][]=y');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame(
            '/errors/query-parameter-has-wrong-shape',
            $problem['type'],
            'One mistake stays one problem rather than being wrapped in an envelope.',
        );
    }

    /**
     * `given.parameter` is the spelling the client used, which is the whole reason it is
     * published: a client highlighting the offending token matches it against its own query
     * string. A hardcoded name finds nothing there — and `availability[foo][]` and
     * `availability[][]` are different mistakes that must not be reported as one.
     */
    #[Test]
    public function a_name_of_the_wrong_shape_is_reported_as_the_client_spelled_it(): void
    {
        foreach (
            [
                'availability[foo][]=x' => 'availability[foo]',
                'availability[][]=x' => 'availability[][]',
                'availability=in_stock' => 'availability',
                // PHP merges these into one array whose first key is `0` — a spelling that
                // appears nowhere in the query. The offending key is the first that cannot
                // have come from `[]`, which is the one the client wrote out.
                'availability[]=in_stock&availability[x]=y' => 'availability[x]',
                'availability[0]=a&availability[2]=b' => 'availability[2]',
                // A nested member after a scalar one. Deciding the shape from the first
                // member alone called this a well-formed list, so the nested member reached
                // code that could only assume it had been refused — and a client mistake
                // answered 500.
                'availability[]=in_stock&availability[][]=x' => 'availability[][]',
                'availability[]=in_stock&availability[1][]=x' => 'availability[][]',
            ] as $query => $spelling
        ) {
            $this->client->request('GET', '/products?' . $query);

            $problem = ResponseBody::json($this->client->getResponse());

            $metadata = $problem['metadata'];
            self::assertIsArray($metadata);

            $given = $metadata['given'];
            self::assertIsArray($given);
            self::assertSame($spelling, $given['parameter'], $query);
        }
    }

    /**
     * A nested member anywhere in the list is refused, not only in first position.
     *
     * The shape was decided from `$value[0]`, so a list whose first member was a scalar
     * looked well-formed however the rest arrived — and the nested member then reached a
     * guard that could only state it was impossible, turning a client mistake into a 500.
     * Position must not decide whether input is refused or crashes the request.
     */
    #[Test]
    public function a_nested_member_is_refused_wherever_it_appears(): void
    {
        foreach (
            [
                'availability[][]=x&availability[]=in_stock',
                'availability[]=in_stock&availability[][]=x',
                'availability[]=a&availability[]=b&availability[][]=x',
            ] as $query
        ) {
            $this->client->request('GET', '/products?' . $query);

            self::assertSame(
                400,
                $this->client->getResponse()->getStatusCode(),
                \sprintf('"%s" is a client mistake, not a server fault.', $query),
            );

            self::assertSame(
                '/errors/query-parameter-has-wrong-shape',
                ResponseBody::json($this->client->getResponse())['type'],
                $query,
            );
        }
    }

    /**
     * An unknown name sent as a list is reported with its brackets, because the accepted set
     * published beside it uses wire spellings — telling a client that wrote `bogus[]` that
     * `bogus` is unknown, next to names like `availability[]`, invites it to conclude the
     * brackets were the problem rather than the name.
     */
    #[Test]
    public function an_unknown_name_is_reported_as_the_client_spelled_it(): void
    {
        foreach (
            [
                'bogus[]=1' => 'bogus[]',
                'bogus=1' => 'bogus',
                // Through the same spelling rule the shape check uses, rather than a second
                // copy: this one reported `bogus[]` for every array shape, naming a token the
                // client never wrote.
                'bogus[foo]=1' => 'bogus[foo]',
                'bogus[][]=1' => 'bogus[][]',
            ] as $query => $spelling
        ) {
            $this->client->request('GET', '/products?' . $query);

            $problem = ResponseBody::json($this->client->getResponse());

            self::assertSame('/errors/query-parameter-unknown', $problem['type'], $query);

            $metadata = $problem['metadata'];
            self::assertIsArray($metadata);

            $given = $metadata['given'];
            self::assertIsArray($given);
            self::assertSame($spelling, $given['parameter'], $query);
        }
    }

    /**
     * PHP keeps only the last of a repeated key, so `?limit=5&limit=1` used to answer a page
     * of one as though `5` had never been sent.
     */
    #[Test]
    public function a_single_value_parameter_sent_twice_is_refused(): void
    {
        foreach ($this->acceptedParameters() as $accepted) {
            if (\str_ends_with($accepted, '[]')) {
                continue;
            }

            $refusal = $this->refusal(\sprintf('/products?%s=1&%s=2', $accepted, $accepted));

            self::assertSame('/errors/query-parameter-repeated', $refusal['type'], $accepted);
            self::assertSame(['parameter' => $accepted], $refusal['given'], $accepted);
        }
    }

    /**
     * A repeat spelled differently each time is still one parameter: percent-encoding is undone
     * before PHP compares keys.
     */
    #[Test]
    public function a_parameter_repeated_under_an_encoded_name_is_refused(): void
    {
        $refusal = $this->refusal('/products?limit=5&l%69mit=1');

        self::assertSame('/errors/query-parameter-repeated', $refusal['type']);
        self::assertSame(['parameter' => 'limit'], $refusal['given']);
    }

    /**
     * Where one of the repeats is in the wrong shape, that spelling is the mistake to name —
     * whichever order PHP's last-wins merge happened to keep a well-shaped value in.
     */
    #[Test]
    public function a_wrongly_shaped_repeat_is_refused_whichever_comes_last(): void
    {
        foreach (
            [
                'availability=in_stock&availability=on_backorder' => ['availability', 'availability[]'],
                'availability[]=in_stock&availability=on_backorder' => ['availability', 'availability[]'],
                'availability=on_backorder&availability[]=in_stock' => ['availability', 'availability[]'],
                // An explicit index colliding with an earlier `[]` member overwrites it.
                'availability[]=in_stock&availability[0]=on_backorder' => ['availability[0]', 'availability[]'],
                'limit=1&limit[]=5' => ['limit[]', 'limit'],
                'limit[]=5&limit=1' => ['limit[]', 'limit'],
            ] as $query => [$spelling, $accepted]
        ) {
            $refusal = $this->refusal('/products?' . $query);

            self::assertSame('/errors/query-parameter-has-wrong-shape', $refusal['type'], $query);
            self::assertSame($spelling, $refusal['given']['parameter'], $query);
            self::assertSame($accepted, $refusal['expected']['parameter'], $query);
        }
    }

    /**
     * Past `max_input_nesting_level` PHP drops the parameter instead of parsing it, so the
     * answer must not change between depth 64 and 65.
     */
    #[Test]
    public function a_parameter_nested_past_what_php_parses_is_refused_like_a_shallower_one(): void
    {
        foreach ([2, 64, 65, 70] as $depth) {
            $spelling = 'availability' . \str_repeat('[]', $depth);
            $refusal = $this->refusal(\sprintf('/products?%s=in_stock', $spelling));

            self::assertSame('/errors/query-parameter-has-wrong-shape', $refusal['type'], (string) $depth);
            self::assertSame('availability[]', $refusal['expected']['parameter'], (string) $depth);
        }

        $spelling = 'availability' . \str_repeat('[]', 65);
        self::assertSame($spelling, $this->refusal('/products?' . $spelling . '=x')['given']['parameter']);

        $spelling = 'bogus' . \str_repeat('[]', 65);
        $refusal = $this->refusal('/products?' . $spelling . '=x');

        self::assertSame('/errors/query-parameter-unknown', $refusal['type']);
        self::assertSame($spelling, $refusal['given']['parameter']);
    }

    /**
     * A key nested too deep makes PHP delete its whole variable, values sent before it
     * included, which must not read as those values having been repeated.
     */
    #[Test]
    public function a_parameter_nested_too_deep_after_a_valid_one_is_refused_for_its_shape(): void
    {
        foreach (['availability[]' => 'availability[]=in_stock', 'limit' => 'limit=5'] as $accepted => $valid) {
            foreach ([2, 65] as $depth) {
                $spelling = \str_replace('[]', '', $accepted) . \str_repeat('[]', $depth);

                // Last, and between two valid values: the one after recreates the variable.
                foreach (['%s&%s=x', '%1$s&%2$s=x&%1$s'] as $layout) {
                    $query = \sprintf($layout, $valid, $spelling);
                    $refusal = $this->refusal('/products?' . $query);

                    self::assertSame('/errors/query-parameter-has-wrong-shape', $refusal['type'], $query);
                    self::assertSame($spelling, $refusal['given']['parameter'], $query);
                    self::assertSame($accepted, $refusal['expected']['parameter'], $query);
                }
            }
        }
    }

    /**
     * PHP deletes a variable at a key nested too deep, so that key is its name's problem: what
     * else the name lost is refused once it is gone, while what PHP kept is still checked.
     */
    #[Test]
    public function a_key_nested_too_deep_is_its_names_only_lost_input(): void
    {
        $deep = 'limit' . \str_repeat('[]', 65);
        $wrongShape = '/errors/query-parameter-has-wrong-shape';

        $cases = [
            '%s=x&limit=5&limit=1' => [[$wrongShape, $deep]],
            'limit=5&limit=1&%s=x' => [[$wrongShape, $deep]],
            'limit=5&limit=1&%s=x&limit=2&limit=3' => [[$wrongShape, $deep]],
            'limit[]=5&limit[]=1&%s=x&limit=2' => [[$wrongShape, $deep]],
            '%s=x&limit[]=1&limit=5' => [[$wrongShape, $deep]],
            '%s=x&limit=5&limit[]=1' => [[$wrongShape, 'limit[]'], [$wrongShape, $deep]],
            '%s=x&limit[a]=1' => [[$wrongShape, 'limit[a]'], [$wrongShape, $deep]],
            'limit=1&limit[0]=2&limit=3&%s=x&limit[0]=4' => [[$wrongShape, 'limit[]'], [$wrongShape, $deep]],
            'limit=5&limit=1&%s=x&sort=code&sort=createdAt' => [[$wrongShape, $deep], ['/errors/query-parameter-repeated', 'sort']],
        ];

        foreach ($cases as $layout => $expected) {
            $this->client->request('GET', '/products?' . \sprintf($layout, $deep));

            self::assertSame(400, $this->client->getResponse()->getStatusCode(), $layout);

            $problem = ResponseBody::json($this->client->getResponse());
            $errors = $problem['errors'] ?? [$problem];
            self::assertIsList($errors);

            $named = [];

            foreach ($errors as $error) {
                self::assertIsArray($error);
                self::assertIsArray($error['metadata']);
                self::assertIsArray($error['metadata']['given']);
                $named[] = [$error['type'], $error['metadata']['given']['parameter']];
            }

            \sort($named);
            \sort($expected);
            self::assertSame($expected, $named, $layout);
        }

        $bogus = 'bogus' . \str_repeat('[]', 65);
        $refusal = $this->refusal(\sprintf('/products?bogus=1&%s=x', $bogus));
        self::assertSame(['/errors/query-parameter-unknown', $bogus], [$refusal['type'], $refusal['given']['parameter']]);
    }

    /**
     * PHP trims a leading space from a name and cuts it at a NUL byte, so both keys below are
     * `limit` to it: a repeat, not a second spelling.
     */
    #[Test]
    public function a_repeat_is_named_as_php_reads_its_key(): void
    {
        foreach (['limit=5&%20limit=1', 'limit=5&limit%00x=1', 'limit=5&limit%00[]=1'] as $query) {
            $refusal = $this->refusal('/products?' . $query);

            self::assertSame('/errors/query-parameter-repeated', $refusal['type'], $query);
            self::assertSame(['parameter' => 'limit'], $refusal['given'], $query);
        }
    }

    /**
     * A dropped key is published back as `given.parameter`, and a JSON body cannot carry the
     * invalid UTF-8 a client may have put in it: those bytes are percent-encoded, as it sent them.
     */
    #[Test]
    public function a_dropped_key_that_is_not_utf8_is_published_with_those_bytes_encoded(): void
    {
        $deep = 'bogus%FF' . \str_repeat('[]', 65);

        $cases = ['[%FF]=1' => '[%FF]', $deep . '=1' => $deep, '[%C3%A9%FF]=1' => '[é%FF]', '[%25%FF]=1' => '[%25%FF]'];

        foreach ($cases as $query => $spelling) {
            $refusal = $this->refusal('/products?' . $query);

            self::assertSame('/errors/query-parameter-unknown', $refusal['type'], $query);
            self::assertSame($spelling, $refusal['given']['parameter'], $query);
        }

        foreach (['[%FF]=1&[%FE]=2', '%5B%FF%5D=1&%5B%25FF%5D=1'] as $query) {
            $this->client->request('GET', '/products?' . $query);

            $errors = ResponseBody::json($this->client->getResponse())['errors'] ?? null;
            self::assertIsList($errors, 'Two different keys are two problems: ' . $query);
            self::assertCount(2, $errors, $query);
        }
    }

    /**
     * PHP drops a value whose name it cannot read, so `?=in_stock` — a template that lost its
     * parameter name — answered the unfiltered catalogue.
     */
    #[Test]
    public function a_value_without_a_readable_name_is_refused(): void
    {
        foreach (['=in_stock' => '', '[x]=1' => '[x]', '%5Bx%5D=1' => '[x]'] as $query => $spelling) {
            $refusal = $this->refusal('/products?' . $query);

            self::assertSame('/errors/query-parameter-unknown', $refusal['type'], $query);
            self::assertSame($spelling, $refusal['given']['parameter'], $query);
        }
    }

    #[Test]
    public function a_repeated_parameter_is_one_problem_however_often_it_repeats(): void
    {
        foreach (
            [
                'limit=1&limit=2&limit=3' => '/errors/query-parameter-repeated',
                'bogus=1&bogus=2' => '/errors/query-parameter-unknown',
                'availability=a&availability=b&availability=c' => '/errors/query-parameter-has-wrong-shape',
            ] as $query => $type
        ) {
            self::assertSame($type, $this->refusal('/products?' . $query)['type'], $query);
        }
    }

    /**
     * Every value check reads what PHP kept, so once input was lost none of them can be trusted
     * to describe what the client sent. A name check reads no value, and still travels with it.
     */
    #[Test]
    public function lost_input_defers_the_value_checks_but_not_the_name_check(): void
    {
        self::assertSame(
            '/errors/query-parameter-repeated',
            $this->refusal('/products?limit=5&limit=1&countMode=maybe')['type'],
        );

        $this->client->request('GET', '/products?limit=5&limit=1&countMode=maybe&bogus=1');

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/request-has-several-problems', $problem['type']);

        $errors = $problem['errors'];
        self::assertIsList($errors);

        self::assertSame(
            ['/errors/query-parameter-unknown', '/errors/query-parameter-repeated'],
            \array_column($errors, 'type'),
        );
    }

    /**
     * A value with no readable name loses nobody else's value, so it travels with the value
     * failures like any unknown name, and it keeps the 406 from answering first.
     */
    #[Test]
    public function a_dropped_name_does_not_defer_the_value_checks(): void
    {
        $this->client->request('GET', '/products?=x&priceMin=6&priceMax=3');

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/request-has-several-problems', $problem['type']);

        $errors = $problem['errors'];
        self::assertIsList($errors);

        self::assertSame(
            ['/errors/query-parameter-unknown', '/errors/query-parameter-invalid'],
            \array_column($errors, 'type'),
        );

        self::assertSame(
            '/errors/query-parameter-unknown',
            $this->refusal('/products?=x&currency=EUR&priceMax=50000')['type'],
        );
    }

    /**
     * The 406 for a price band in a currency this shop does not price in reads `currency`, so it
     * must not answer about a currency PHP picked from two.
     */
    #[Test]
    public function a_repeated_currency_is_refused_before_it_is_priced(): void
    {
        self::assertSame(
            '/errors/query-parameter-repeated',
            $this->refusal('/products?currency=CZK&currency=EUR&priceMax=50000')['type'],
        );
    }

    /**
     * The check compares what was sent with what PHP kept, so every spelling that loses nothing
     * must still be served.
     */
    #[Test]
    public function input_php_keeps_whole_is_served(): void
    {
        foreach (
            [
                'availability[]=in_stock&availability[]=on_backorder',
                'availability%5B%5D=in_stock&availability%5B%5D=on_backorder',
                'availability[0]=in_stock&availability[1]=on_backorder',
                'availability[]=in_stock&availability[]=in_stock',
                '&&limit=1&',
                'limit=1&currency=CZK&sort=code&direction=desc',
            ] as $query
        ) {
            $this->client->request('GET', '/products?' . $query);

            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $query);
        }
    }

    /**
     * The published name carries the brackets, so a client reading `/openapi` and a client
     * correcting a typo see the same spelling the endpoint accepts.
     */
    #[Test]
    public function a_multi_value_parameter_is_published_with_its_brackets(): void
    {
        $this->client->request('GET', '/openapi.json');

        $paths = ResponseBody::json($this->client->getResponse())['paths'];
        self::assertIsArray($paths);

        $collection = $paths['/products'];
        self::assertIsArray($collection);

        $operation = $collection['get'];
        self::assertIsArray($operation);

        $declared = $operation['parameters'];
        self::assertIsArray($declared);

        $parameters = \array_column($declared, 'schema', 'name');

        self::assertArrayHasKey('availability[]', $parameters);
        self::assertArrayNotHasKey('availability', $parameters, 'One name, one shape.');

        $schema = $parameters['availability[]'];
        self::assertIsArray($schema);
        self::assertSame('array', $schema['type']);

        $items = $schema['items'];
        self::assertIsArray($items);
        self::assertSame(
            \array_column(Availability::cases(), 'value'),
            $items['enum'],
            'The published cases are the cases the filter checks against.',
        );
    }

    /**
     * Every parameter this endpoint accepts, in the order it publishes them.
     *
     * Asked of the registry rather than restated, so a module declaring a tenth parameter is
     * covered by the uniformity test without editing this file — which is the property that
     * test exists to pin. A hand-written list would keep passing while the new name went on
     * answering array syntax bluntly.
     *
     * @return list<string>
     */
    private function acceptedParameters(): array
    {
        return self::getContainer()
            ->get(QueryParameterRegistry::class)
            ->acceptedNames(OperationName::ProductCollection);
    }

    /**
     * @return array{type: mixed, given: array<mixed>, expected: array<mixed>}
     */
    private function refusal(string $uri): array
    {
        $this->client->request('GET', $uri);

        self::assertSame(400, $this->client->getResponse()->getStatusCode(), $uri);

        $problem = ResponseBody::json($this->client->getResponse());

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata, $uri);

        $given = $metadata['given'] ?? [];
        self::assertIsArray($given, $uri);

        $expected = $metadata['expected'] ?? [];
        self::assertIsArray($expected, $uri);

        return ['type' => $problem['type'], 'given' => $given, 'expected' => $expected];
    }

    /**
     * The codes whose product is priced within the band, in code order.
     *
     * Derived from the fixture prices so an expectation cannot drift from them, and it
     * accounts for the second variant the way the filter does — any variant in range makes
     * the product match.
     *
     * @return list<string>
     */
    private function codesPricedBetween(int $minimum, int $maximum): array
    {
        $codes = [];

        foreach (self::PRICES + ['1006' => self::UNTRANSLATED_PRICE] as $code => $price) {
            // Cast first, for the same reason setUp() does: PHP turns a numeric-string array
            // key into an int, so comparing it against the string constant below is always
            // false — which silently dropped the second variant from every expectation this
            // helper built, and would have gone on passing.
            $code = (string) $code;

            $variantPrices = [$price];

            if ($code === self::MULTI_VARIANT_CODE) {
                $variantPrices[] = self::CHEAPEST_VARIANT_PRICE;
            }

            foreach ($variantPrices as $variantPrice) {
                if ($variantPrice >= $minimum && $variantPrice <= $maximum) {
                    $codes[] = $code;

                    break;
                }
            }
        }

        \sort($codes);

        return $codes;
    }

}
