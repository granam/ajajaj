<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The published error contract, end to end.
 *
 * `type` is the member a client branches on, so these assertions are the contract itself:
 * changing a slug here breaks every client that switched on it. With the other tests that expect
 * a `type`, they say which error publishes which, as PublishedProblemTypesTest's list does not.
 */
class ErrorContractTest extends WorkerModeWebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Locale('cs', default: true));

        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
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

        return ResponseBody::json($this->client->getResponse());
    }

    #[Test]
    public function an_unknown_sort_field_publishes_its_type_and_the_allowed_values(): void
    {
        $problem = $this->problemFor('/products?sort=price');

        self::assertSame('/errors/sort-field-unknown', $problem['type']);
        self::assertSame('Sort field unknown', $problem['title']);
        self::assertSame(400, $problem['status']);
        self::assertSame('sort', $problem['metadata']['given']['parameter']);
        self::assertSame('price', $problem['metadata']['given']['value']);
        self::assertSame(['code', 'createdAt'], $problem['metadata']['expected']['allowed']);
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

        self::assertSame('/errors/cursor-unreadable', $badCursor['type']);
        self::assertSame('after', $badCursor['metadata']['given']['parameter']);
        self::assertNotSame($badSort['type'], $badCursor['type']);
    }

    #[Test]
    public function an_out_of_range_limit_publishes_the_bounds_it_had_to_satisfy(): void
    {
        $problem = $this->problemFor('/products?limit=5000');

        self::assertSame('/errors/query-parameter-invalid', $problem['type']);
        self::assertSame('limit', $problem['metadata']['given']['parameter']);
        self::assertSame(5000, $problem['metadata']['given']['value']);
        self::assertSame(1, $problem['metadata']['expected']['minimum']);
        self::assertSame(100, $problem['metadata']['expected']['maximum']);
    }

    #[Test]
    public function an_invalid_count_mode_publishes_the_values_it_accepts(): void
    {
        $problem = $this->problemFor('/products?countMode=maybe');

        self::assertSame('countMode', $problem['metadata']['given']['parameter']);
        self::assertSame('maybe', $problem['metadata']['given']['value']);
        self::assertSame(['none', 'estimate', 'exact'], $problem['metadata']['expected']['allowed']);
        self::assertSame('countMode must be one of: none, estimate, exact.', $problem['detail']);
    }

    /**
     * The failure this exists to prevent is silent: `?limitt=5` returned the default page
     * size and `?countmode=exact` a page with no total, both with a 200, so the API looked
     * like it had answered. Casing matters because query parameter names are case-sensitive
     * per RFC 3986 — a slip is a *different valid parameter*, not an obvious error.
     */
    #[Test]
    public function a_parameter_this_endpoint_does_not_accept_is_refused(): void
    {
        foreach ([
            // Each endpoint publishes its *own* accepted set — the detail endpoint takes a
            // currency and nothing else, so a client correcting a typo is not offered names
            // that would be refused here.
            '/products?nonsense=1' => ['nonsense', 'limit'],
            '/products?limitt=5' => ['limitt', 'limit'],
            '/products?countmode=exact' => ['countmode', 'countMode'],
            '/products/1560?nonsense=1' => ['nonsense', 'currency'],
        ] as $uri => [$expectedParameter, $expectedAllowed]) {
            $problem = $this->problemFor($uri);

            self::assertSame('/errors/query-parameter-unknown', $problem['type'], $uri);
            self::assertSame(400, $problem['status'], $uri);
            self::assertSame($expectedParameter, $problem['metadata']['given']['parameter'], $uri);
            self::assertContains($expectedAllowed, $problem['metadata']['expected']['allowed'], $uri);
        }
    }

    /**
     * An unknown name is a malformed request whether or not the product exists, so it must
     * not be answered with 404 — that would tell a client its typo was a missing product.
     */
    #[Test]
    public function an_unknown_parameter_outranks_an_unknown_product(): void
    {
        $problem = $this->problemFor('/products/9999?nonsense=1');

        self::assertSame('/errors/query-parameter-unknown', $problem['type']);
    }

    /**
     * Two typos are two problems, for the same reason two bad values are.
     */
    #[Test]
    public function several_unknown_parameters_are_all_reported(): void
    {
        $problem = $this->problemFor('/products?nonsense=1&alsoWrong=2');

        self::assertSame('/errors/request-has-several-problems', $problem['type']);
        self::assertSame(
            ['nonsense', 'alsoWrong'],
            \array_map(
                static fn(array $each): string => $each['metadata']['given']['parameter'],
                $problem['errors'],
            ),
        );
    }

    /**
     * Nested under `product` inside metadata, never a bare `code` at the top level: beside
     * `status`, `code` reads as a response or error code, which it is not. The object is what
     * qualifies it, so the name stays `code` and the path says whose.
     */
    #[Test]
    public function a_missing_product_publishes_the_code_that_was_not_found(): void
    {
        $problem = $this->problemFor('/products/9999');

        self::assertSame('/errors/product-not-found', $problem['type']);
        self::assertSame(404, $problem['status']);
        self::assertSame(['code' => '9999'], $problem['metadata']['product']);
    }

    #[Test]
    public function an_unpriced_currency_publishes_the_currency_that_was_refused(): void
    {
        $problem = $this->problemFor('/products/1560?currency=EUR');

        self::assertSame('/errors/currency-not-priced', $problem['type']);
        self::assertSame(406, $problem['status']);
        self::assertSame('EUR', $problem['metadata']['given']['value']);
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
        self::assertSame($fromDetail['metadata']['given']['value'], $fromList['metadata']['given']['value']);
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
            '/products?countMode=maybe' => 'countMode',
            '/products?direction=sideways' => 'direction',
            '/products?after=not-a-cursor' => 'after',
        ] as $uri => $expectedParameter) {
            self::assertSame($expectedParameter, $this->problemFor($uri)['metadata']['given']['parameter'] ?? null, $uri);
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
            '/products?countMode=maybe' => 'maybe',
            '/products?direction=sideways' => 'sideways',
        ] as $uri => $rejected) {
            self::assertSame($rejected, $this->problemFor($uri)['metadata']['given']['value'] ?? null, $uri);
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
     * A type URI carries no host, so one error kind has one identity everywhere it is served.
     * An absolute URI built from a per-deployment base gave stage and production different
     * identifiers for the same error — which RFC 9457 §3.1.1 treats as two distinct problem
     * types, so a client branching correctly against one environment branched wrongly against
     * the other. The URI identifies; it is not a link, and nothing dereferences it.
     */
    #[Test]
    public function type_uris_carry_no_host_so_they_do_not_vary_per_deployment(): void
    {
        $problem = $this->problemFor('/products?sort=price');

        self::assertStringStartsWith('/errors/', $problem['type']);
    }

    /**
     * Two bad parameters are two problems, not one problem with plural metadata.
     *
     * The envelope can only carry one `type`, so a client branching on it would handle the
     * first failure and never learn about the second. Each member of `errors` therefore
     * carries its own type, and its own singular given/expected pair — which is why
     * `expected` never needs a multi-parameter form.
     */
    #[Test]
    public function a_request_wrong_in_several_ways_reports_every_failure(): void
    {
        $problem = $this->problemFor('/products?limit=5000&countMode=maybe&direction=sideways');

        self::assertSame('/errors/request-has-several-problems', $problem['type']);
        self::assertSame(400, $problem['status']);
        self::assertCount(3, $problem['errors']);

        $parameters = \array_map(
            static fn(array $each): string => $each['metadata']['given']['parameter'],
            $problem['errors'],
        );

        self::assertSame(['limit', 'countMode', 'direction'], $parameters, 'each member names its own parameter');
    }

    /**
     * Each member is a whole problem, so a client reads it exactly as it reads a single-error
     * body — same members, same meanings, no reduced variant to learn.
     */
    #[Test]
    public function every_member_of_the_errors_array_is_a_whole_problem(): void
    {
        $problem = $this->problemFor('/products?limit=5000&countMode=maybe');

        foreach ($problem['errors'] as $index => $each) {
            self::assertSame(
                ['type', 'title', 'status', 'detail', 'metadata'],
                \array_keys($each),
                \sprintf('errors[%d]', $index),
            );
            self::assertStringStartsWith('/errors/', $each['type']);
            self::assertArrayHasKey('given', $each['metadata']);
            self::assertArrayHasKey('expected', $each['metadata']);
        }
    }

    /**
     * One failure stays one problem. Wrapping it would make every client unwrap a
     * single-element array forever, for what is overwhelmingly the common case.
     */
    #[Test]
    public function a_single_failure_is_not_wrapped_in_an_errors_array(): void
    {
        $problem = $this->problemFor('/products?limit=5000');

        self::assertArrayNotHasKey('errors', $problem);
        self::assertSame('/errors/query-parameter-invalid', $problem['type']);
    }

    /**
     * Always published, so a client never has to distinguish "no circumstances" from "this
     * build omitted them", and an object even when empty, since the schema types it as one.
     */
    #[Test]
    public function every_error_publishes_metadata_even_when_it_has_none(): void
    {
        $this->client->request('GET', '/no-such-route');
        $body = ResponseBody::of($this->client->getResponse());

        self::assertStringContainsString('"metadata":{}', $body);
    }
}
