<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\ResponseBody;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProductCollectionEndpointTest extends WebTestCase
{
    /**
     * How many products setUp() persists. Named because three assertions depend on it and
     * none of them is about the number — adding a fixture should not mean hunting literals.
     */
    private const int CATALOGUE_SIZE = 6;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $czech = new Locale('cs', default: true);
        $this->entityManager->persist($czech);
        $this->entityManager->persist(new Locale('pl'));

        foreach (['1001', '1002', '1003', '1004', '1005'] as $code) {
            $product = new Product($code, new Money(47000, 'CZK'), FixedClock::instant());
            $product->translate('cs', 'Krém ' . $code, 'krem-' . $code, 'Popis.');
            $this->entityManager->persist($product);
        }

        // Everything above is translated, in stock and described alike, which is the one
        // case where two assembly paths agree whatever they do. This one varies the fields
        // that are conditional — fallback disclosure, availability, a null description —
        // so that comparing the endpoints can actually fail.
        $untranslated = new Product('1006', new Money(62000, 'CZK'), FixedClock::instant());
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
     * The success-path counterpart to ProblemTypeTest's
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
     * Silently ignoring an unknown sort would return the catalogue in some other order and
     * look like it worked.
     */
    #[Test]
    public function an_unknown_sort_field_is_refused(): void
    {
        $this->client->request('GET', '/products?sort=price');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function a_malformed_cursor_is_refused_rather_than_ignored(): void
    {
        $this->client->request('GET', '/products?after=not-a-cursor');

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
        $codes = \array_column($this->productsOf('/products?sort=code&availability=in_stock'), 'code');

        self::assertSame(['1001', '1002', '1003', '1004', '1005'], $codes);
    }

    #[Test]
    public function it_filters_to_the_other_state_just_as_well(): void
    {
        $codes = \array_column($this->productsOf('/products?sort=code&availability=out_of_stock'), 'code');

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
            $this->productsOf('/products?sort=code&availability=in_stock,out_of_stock'),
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
        $page = $this->get('/products?limit=2&countMode=exact&availability=in_stock');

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
        $uri = '/products?limit=2&sort=code&availability=in_stock';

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

            $uri = '/products?limit=2&sort=code&availability=in_stock&after=' . \urlencode($next);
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
        $this->client->request('GET', '/products?availability=maybe');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame('/errors/invalid-query-parameter', $problem['type']);

        $metadata = $problem['metadata'];
        self::assertIsArray($metadata);

        $given = $metadata['given'];
        self::assertIsArray($given);
        self::assertSame('availability', $given['parameter']);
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
        $this->client->request('GET', '/products?availability=in_stock,nonsense');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    /**
     * A trailing comma is what a client's own join produces, and it still names exactly one
     * state. Refusing it would reject a well-formed question over a separator, and the
     * problem it published would point at an empty string — telling a client that highlights
     * `given.value` to highlight nothing.
     */
    #[Test]
    public function a_separator_with_no_state_after_it_is_not_a_mistake(): void
    {
        foreach (['in_stock,', ',in_stock', 'in_stock,,out_of_stock'] as $requested) {
            $codes = \array_column(
                $this->productsOf('/products?sort=code&availability=' . \urlencode($requested)),
                'code',
            );

            self::assertNotSame([], $codes, $requested);
            self::assertContains('1001', $codes, $requested);
        }
    }

    /**
     * One malformed parameter is one failure. Reporting each empty component separately made
     * `,` publish two byte-identical members of `errors` — which is reserved for genuinely
     * distinct failures, and told a client there were two independent things to fix while
     * giving it no way to tell them apart.
     */
    #[Test]
    public function separators_alone_filter_nothing_rather_than_reporting_one_mistake_twice(): void
    {
        $page = $this->get('/products?availability=,&countMode=exact');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(self::CATALOGUE_SIZE, $page['total'], 'Separators alone constrain nothing.');
    }

    /**
     * A state the flag resolver never returns is still a *valid* thing to ask for: the four
     * cases are published so a client written today keeps working when the stock ledger
     * starts producing them. So this is an empty page, not a 400.
     */
    #[Test]
    public function a_state_nothing_is_in_yet_is_an_empty_page_not_a_refusal(): void
    {
        $page = $this->get('/products?availability=pre_order&countMode=exact');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $page['products']);
        self::assertSame(0, $page['total']);
    }
}
