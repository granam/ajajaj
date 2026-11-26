<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api;

use Ajajaj\Authorization\Viewer\Viewer;
use Ajajaj\Catalogue\Api\ProductResource;
use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Pipeline\AlwaysActiveHookActivation;
use Ajajaj\Pipeline\Exceptions\RenderChangedPageMembership;
use Ajajaj\Pipeline\HookOrderResolver;
use Ajajaj\Pipeline\OrderedPipeline;
use Ajajaj\Pipeline\PipelineContext;
use Ajajaj\Pipeline\PipelineStage;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\Pipeline\Fixture\RecordingPipelineHook;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Render may reshape a page's DTOs; it may not change which products are on it.
 *
 * The page's `next`, `total` and `totalIsExact` are captured after Fetch, while `products`
 * is whatever Render left behind. A hook that adds or drops a resource therefore yields a
 * page whose own metadata describes a different set — and the paging consequence is worse
 * than the arithmetic one: `next` is a keyset cursor encoded from the last *matched* row,
 * so a client following it resumes from a product it was never shown and the dropped ones
 * are skipped silently.
 *
 * Refusing is the same call this API already makes for `?limit=5000`, which is rejected
 * rather than clamped precisely because returning fewer rows than the client's paging
 * logic assumes is how a client never learns otherwise.
 */
class RenderHookMembershipTest extends WorkerModeWebTestCase
{
    private const int CATALOGUE_SIZE = 3;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        RecordingPipelineHook::reset();

        $this->entityManager->persist(new Locale('cs', default: true));

        for ($index = 1; $index <= self::CATALOGUE_SIZE; ++$index) {
            $code = (string) (2000 + $index);
            $product = new Product($code, new Money(10000 * $index, 'CZK'), FixedClock::instant());
            $product->translate('cs', 'Krém ' . $code, 'krem-' . $code, 'Popis.');
            $this->entityManager->persist($product);
        }

        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        // The recorder is static, so a closure left behind would run inside every later
        // test in the process and fail them somewhere else entirely.
        RecordingPipelineHook::reset();

        parent::tearDown();
    }

    /**
     * The refusal a request produced, with the kernel's error page out of the way.
     *
     * Asserting the status alone would accept *any* server fault — a fixture typo, a
     * serialization error, an unrelated exception in the hook — as evidence the guard
     * fired. Worse for a check written inside a hook closure: it runs within the kernel,
     * so a failed PHPUnit assertion is caught by the exception handler and rendered as the
     * same 500 the test was asserting, making a broken test pass.
     */
    private function refusalFrom(string $uri): RenderChangedPageMembership
    {
        $this->client->catchExceptions(false);

        try {
            $this->client->request('GET', $uri);
        } catch (RenderChangedPageMembership $refusal) {
            return $refusal;
        } finally {
            // Restored, so a later request in the same test still renders an error response
            // rather than throwing out of the kernel. Nothing needs that today; leaving the
            // flag flipped is the kind of shared setup that breaks a test written months
            // later for reasons its author cannot see from its own body.
            $this->client->catchExceptions(true);
        }

        self::fail('A Render hook that changed the page membership should have been refused.');
    }

    #[Test]
    public function a_render_hook_that_drops_a_product_is_refused(): void
    {
        RecordingPipelineHook::$onRender = static function (PipelineContext $context): void {
            $resources = $context->resources();
            \array_pop($resources);
            $context->setResources($resources);
        };

        $refusal = $this->refusalFrom('/products');

        self::assertStringContainsString(
            \sprintf(
                'The Render hook "test_recording_render" changed the page from %d resource(s) to %d.',
                self::CATALOGUE_SIZE,
                self::CATALOGUE_SIZE - 1,
            ),
            $refusal->getMessage(),
            'The refusal must report the hook and both counts, so the reader knows which way it moved.',
        );
    }

    #[Test]
    public function a_render_hook_that_adds_a_product_is_refused(): void
    {
        RecordingPipelineHook::$onRender = static function (PipelineContext $context): void {
            $resources = $context->resources();

            // Built from nothing rather than copied from a resource in the page: an
            // assertion inside the closure runs within the kernel, whose exception handler
            // turns a failed one into the very 500 this test used to accept — so a broken
            // check would have made the test pass more reliably, not less.
            $resources[] = new ProductResource(
                code: '9999',
                name: 'Přidaný krém',
                slug: 'pridany-krem',
                description: null,
                price: 12345,
                currency: 'CZK',
                priceIncludesTax: true,
                availability: 'in_stock',
            );

            $context->setResources($resources);
        };

        $refusal = $this->refusalFrom('/products');

        self::assertStringContainsString(
            \sprintf('from %d resource(s) to %d', self::CATALOGUE_SIZE, self::CATALOGUE_SIZE + 1),
            $refusal->getMessage(),
            'Adding a resource at Render breaks `total` and the cursor in the same way '
            . 'dropping one does, and must be refused alike.',
        );
    }

    #[Test]
    public function the_refusal_names_the_offending_hook(): void
    {
        RecordingPipelineHook::$onRender = static function (PipelineContext $context): void {
            $context->setResources([]);
        };

        // Naming the hook is the whole point: the page is assembled from four stages and any
        // number of plugins, so "the count changed" without a name leaves the reader to
        // bisect the hook list.
        self::assertStringContainsString(
            'test_recording_render',
            $this->refusalFrom('/products')->getMessage(),
            'The refusal must name the hook that changed the membership.',
        );
    }

    #[Test]
    public function a_render_hook_may_still_reshape_a_resource(): void
    {
        RecordingPipelineHook::$onRender = static function (PipelineContext $context): void {
            $reshaped = [];

            foreach ($context->resources() as $resource) {
                self::assertInstanceOf(ProductResource::class, $resource);

                $reshaped[] = new ProductResource(
                    code: $resource->code,
                    name: \strtoupper($resource->name),
                    slug: $resource->slug,
                    description: $resource->description,
                    price: $resource->price,
                    currency: $resource->currency,
                    priceIncludesTax: $resource->priceIncludesTax,
                    availability: $resource->availability,
                    fallback: $resource->fallback,
                );
            }

            $context->setResources($reshaped);
        };

        $this->client->request('GET', '/products');

        self::assertSame(
            200,
            $this->client->getResponse()->getStatusCode(),
            'Replacing every resource with a reshaped one keeps the membership, which is '
            . 'what Render is for — the guard must not catch it.',
        );

        $body = ResponseBody::json($this->client->getResponse());
        $products = $body['products'] ?? null;
        self::assertIsList($products);
        self::assertCount(self::CATALOGUE_SIZE, $products);

        // Reading the names back is what separates this from an_untouched_page_is_unaffected:
        // without it the test passes just as well when the hook never ran, so it would prove
        // the guard admits a reshape without a reshape ever having happened.
        foreach ($products as $product) {
            self::assertIsArray($product);
            $name = $product['name'] ?? null;
            self::assertIsString($name);
            self::assertSame(\strtoupper($name), $name, 'The hook uppercased every name.');
        }
    }

    #[Test]
    public function the_guard_can_be_switched_off(): void
    {
        // Built directly rather than through the container: the flag is a compile-time
        // parameter, so the kernel this test client booted has it on and no amount of
        // request-time arrangement can turn it off. Production runs the other branch, and
        // an untested branch is how a performance switch quietly becomes a correctness one.
        $pipeline = new OrderedPipeline(
            hooks: [new RecordingPipelineHook(PipelineStage::Render)],
            orderResolver: new HookOrderResolver(),
            activation: new AlwaysActiveHookActivation(),
            guardPageMembership: false,
        );

        RecordingPipelineHook::$onRender = static function (PipelineContext $context): void {
            $context->setResources([]);
        };

        $context = new PipelineContext(
            criteria: new Criteria(),
            locale: 'cs',
            currency: 'CZK',
            viewer: Viewer::anonymous(),
        );
        $context->setResources([new \stdClass()]);

        $pipeline->run(PipelineStage::Render, $context);

        self::assertSame([], $context->resources(), 'With the guard off the hook is not policed.');
    }

    #[Test]
    public function an_untouched_page_is_unaffected(): void
    {
        $this->client->request('GET', '/products');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }
}
