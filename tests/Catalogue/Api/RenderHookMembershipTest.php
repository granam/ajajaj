<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api;

use Ajajaj\Catalogue\Api\ProductResource;
use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Pipeline\PipelineContext;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\Pipeline\Fixture\RecordingHook;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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
final class RenderHookMembershipTest extends WebTestCase
{
    private const int CATALOGUE_SIZE = 3;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        RecordingHook::reset();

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
        RecordingHook::reset();

        parent::tearDown();
    }

    #[Test]
    public function a_render_hook_that_drops_a_product_is_refused(): void
    {
        RecordingHook::$onRender = static function (PipelineContext $context): void {
            $resources = $context->resources();
            \array_pop($resources);
            $context->setResources($resources);
        };

        $this->client->request('GET', '/products');

        self::assertSame(
            500,
            $this->client->getResponse()->getStatusCode(),
            'A Render hook that changes the page membership must be refused, not served as a '
            . 'page whose cursor and total describe a different set.',
        );
    }

    #[Test]
    public function a_render_hook_that_adds_a_product_is_refused(): void
    {
        RecordingHook::$onRender = static function (PipelineContext $context): void {
            $resources = $context->resources();
            $first = $resources[0];
            self::assertInstanceOf(ProductResource::class, $first);

            $resources[] = new ProductResource(
                code: '9999',
                name: 'Přidaný krém',
                slug: 'pridany-krem',
                description: null,
                price: $first->price,
                currency: $first->currency,
                priceIncludesTax: $first->priceIncludesTax,
                availability: $first->availability,
            );

            $context->setResources($resources);
        };

        $this->client->request('GET', '/products');

        self::assertSame(
            500,
            $this->client->getResponse()->getStatusCode(),
            'Adding a resource at Render breaks `total` and the cursor in the same way '
            . 'dropping one does, and must be refused alike.',
        );
    }

    #[Test]
    public function the_refusal_names_the_offending_hook(): void
    {
        RecordingHook::$onRender = static function (PipelineContext $context): void {
            $context->setResources([]);
        };

        $this->client->catchExceptions(false);

        try {
            $this->client->request('GET', '/products');
            self::fail('A Render hook that emptied the page should have been refused.');
        } catch (\LogicException $refusal) {
            // Naming the hook is the whole point: the page is assembled from four stages and
            // any number of plugins, so "the count changed" without a name leaves the reader
            // to bisect the hook list.
            self::assertStringContainsString(
                'test_recording_render',
                $refusal->getMessage(),
                'The refusal must name the hook that changed the membership.',
            );
        }
    }

    #[Test]
    public function a_render_hook_may_still_reshape_a_resource(): void
    {
        RecordingHook::$onRender = static function (PipelineContext $context): void {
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
    }

    #[Test]
    public function an_untouched_page_is_unaffected(): void
    {
        $this->client->request('GET', '/products');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }
}
