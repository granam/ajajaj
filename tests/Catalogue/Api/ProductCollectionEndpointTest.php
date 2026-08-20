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

    #[Test]
    public function it_lists_products(): void
    {
        $page = $this->get('/products?sort=code');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(5, $page['products']);
        self::assertSame('1001', $page['products'][0]['code']);
    }

    #[Test]
    public function each_listed_product_carries_the_same_fields_as_the_detail_endpoint(): void
    {
        $listed = $this->get('/products?sort=code')['products'][0];
        $detailed = $this->get('/products/1001');

        self::assertSame($detailed, $listed);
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
        self::assertSame(5, $page['total']);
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

        self::assertSame(5, $page['total']);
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

        self::assertSame(['1001', '1002', '1003', '1004', '1005'], $seen);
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

        self::assertSame(['1005', '1004', '1003', '1002', '1001'], \array_column($page['products'], 'code'));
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
}
