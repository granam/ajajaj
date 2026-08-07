<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The published error contract, end to end.
 *
 * `type` is the member a client branches on, so these assertions are the contract itself:
 * changing a slug here breaks every client that switched on it, and the test is what makes
 * that a deliberate act rather than a side effect of renaming a class.
 */
final class ProblemTypeTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Locale('cs', default: true));

        $product = new Product('1560', new Money(47000, 'CZK'));
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Popis.');
        $entityManager->persist($product);
        $entityManager->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function problemFor(string $uri): array
    {
        $this->client->request('GET', $uri);

        return \json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function an_unknown_sort_field_publishes_its_type_and_the_allowed_values(): void
    {
        $problem = $this->problemFor('/products?sort=price');

        self::assertStringEndsWith('/errors/unknown-sort-field', $problem['type']);
        self::assertSame('Unknown sort field', $problem['title']);
        self::assertSame(400, $problem['status']);
        self::assertSame('sort', $problem['metadata']['parameter']);
        self::assertSame('price', $problem['metadata']['value']);
        self::assertSame(['code', 'createdAt'], $problem['metadata']['allowed']);
    }

    /**
     * The distinction the old `about:blank` could not express: both are 400s, and a client
     * had to string-match prose to tell them apart. The remedies differ — correct the
     * parameter, versus restart the collection.
     */
    #[Test]
    public function a_bad_cursor_and_a_bad_sort_field_are_different_kinds_of_error(): void
    {
        $badCursor = $this->problemFor('/products?after=not-a-cursor');
        $badSort = $this->problemFor('/products?sort=price');

        self::assertStringEndsWith('/errors/unreadable-cursor', $badCursor['type']);
        self::assertSame('after', $badCursor['metadata']['parameter']);
        self::assertNotSame($badSort['type'], $badCursor['type']);
    }

    #[Test]
    public function an_out_of_range_limit_publishes_the_bounds_it_had_to_satisfy(): void
    {
        $problem = $this->problemFor('/products?limit=5000');

        self::assertStringEndsWith('/errors/invalid-query-parameter', $problem['type']);
        self::assertSame('limit', $problem['metadata']['parameter']);
        self::assertSame(5000, $problem['metadata']['value']);
        self::assertSame(1, $problem['metadata']['minimum']);
        self::assertSame(100, $problem['metadata']['maximum']);
    }

    #[Test]
    public function an_invalid_count_mode_publishes_the_values_it_accepts(): void
    {
        $problem = $this->problemFor('/products?count=maybe');

        self::assertSame('count', $problem['metadata']['parameter']);
        self::assertSame('maybe', $problem['metadata']['value']);
        self::assertSame(['none', 'estimate', 'exact'], $problem['metadata']['allowed']);
    }

    /**
     * Named productCode inside metadata, not code at the top level: beside `status`, a bare
     * `code` reads as a response or error code, which it is not.
     */
    #[Test]
    public function a_missing_product_publishes_the_code_that_was_not_found(): void
    {
        $problem = $this->problemFor('/products/9999');

        self::assertStringEndsWith('/errors/product-not-found', $problem['type']);
        self::assertSame(404, $problem['status']);
        self::assertSame('9999', $problem['metadata']['productCode']);
    }

    #[Test]
    public function an_unpriced_currency_publishes_the_currency_that_was_refused(): void
    {
        $problem = $this->problemFor('/products/1560?currency=EUR');

        self::assertStringEndsWith('/errors/currency-not-priced', $problem['type']);
        self::assertSame(406, $problem['status']);
        self::assertSame('EUR', $problem['metadata']['value']);
    }

    /**
     * The list and detail endpoints refuse an unpriced currency through different code
     * paths — the presenter and the single-product provider. A client must not have to know
     * which it hit.
     */
    #[Test]
    public function both_endpoints_refuse_an_unpriced_currency_identically(): void
    {
        $fromDetail = $this->problemFor('/products/1560?currency=EUR');
        $fromList = $this->problemFor('/products?currency=EUR');

        self::assertSame($fromDetail['type'], $fromList['type']);
        self::assertSame($fromDetail['metadata']['value'], $fromList['metadata']['value']);
    }

    /**
     * Consistency is the point of an extension convention: a client that learns
     * `parameter` on one error must be able to read it on every error that has one.
     */
    #[Test]
    public function every_parameter_error_names_the_parameter_the_same_way(): void
    {
        foreach ([
            '/products?sort=price' => 'sort',
            '/products?limit=5000' => 'limit',
            '/products?count=maybe' => 'count',
            '/products?direction=sideways' => 'direction',
            '/products?after=not-a-cursor' => 'after',
        ] as $uri => $expectedParameter) {
            self::assertSame($expectedParameter, $this->problemFor($uri)['metadata']['parameter'] ?? null, $uri);
        }
    }

    /**
     * `value` must mean the same thing everywhere it appears, or a client cannot read it
     * without first knowing which error produced it.
     */
    #[Test]
    public function every_parameter_error_publishes_the_value_it_rejected(): void
    {
        foreach ([
            '/products?sort=price' => 'price',
            '/products?count=maybe' => 'maybe',
            '/products?direction=sideways' => 'sideways',
        ] as $uri => $rejected) {
            self::assertSame($rejected, $this->problemFor($uri)['metadata']['value'] ?? null, $uri);
        }
    }

    /**
     * The envelope is RFC 9457's four members and nothing else; everything specific to the
     * error kind lives under `metadata`. Asserted so that a future error cannot quietly
     * reintroduce a domain field at the top level.
     */
    #[Test]
    public function domain_data_never_appears_beside_the_standard_members(): void
    {
        foreach ([
            '/products?sort=price',
            '/products?limit=5000',
            '/products/9999',
            '/products/1560?currency=EUR',
        ] as $uri) {
            $keys = \array_keys($this->problemFor($uri));

            // 'exception' is debug-only and asserted elsewhere; tests run with debug on.
            self::assertSame(
                ['type', 'title', 'status', 'detail', 'metadata'],
                \array_values(\array_diff($keys, ['exception'])),
                $uri,
            );
        }
    }

    /**
     * `metadata` describes one error, so it is an object. RFC 9457's `errors` array means
     * something different — several distinct failures — and publishing a single failure
     * under that name said the wrong thing about the body.
     */
    #[Test]
    public function metadata_describes_one_error_and_is_not_a_list(): void
    {
        $problem = $this->problemFor('/products?sort=price');

        self::assertIsArray($problem['metadata']);
        self::assertArrayNotHasKey(0, $problem['metadata']);
        self::assertArrayNotHasKey('errors', $problem);
    }

    #[Test]
    public function every_error_is_served_as_problem_json(): void
    {
        $this->client->request('GET', '/products?sort=price');

        self::assertSame(
            'application/problem+json',
            $this->client->getResponse()->headers->get('Content-Type'),
        );
    }

    /**
     * A type URI is only useful if it is absolute — a client storing or logging it must be
     * able to resolve it later, away from the request that produced it.
     */
    #[Test]
    public function type_uris_are_absolute(): void
    {
        $problem = $this->problemFor('/products?sort=price');

        self::assertStringStartsWith('https://', $problem['type']);
    }
}
