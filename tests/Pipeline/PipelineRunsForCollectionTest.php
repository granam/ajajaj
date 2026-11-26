<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Pipeline;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Pipeline\PipelineContext;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\Pipeline\Fixture\RecordingPipelineHook;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;

/**
 * Proves the collection endpoint actually runs the pipeline.
 *
 * Without this, every other test still passes if the stages stop being invoked — the
 * endpoint would work and the extension mechanism would be silently dead, which is the
 * worst version of this failure: plugins would install, register, and do nothing.
 */
class PipelineRunsForCollectionTest extends WorkerModeWebTestCase
{
    protected function setUp(): void
    {
        RecordingPipelineHook::reset();
    }

    protected function tearDown(): void
    {
        RecordingPipelineHook::reset();

        parent::tearDown();
    }

    private function seedCatalogue(string ...$codes): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Locale('cs', default: true));

        foreach ($codes as $code) {
            $product = new Product($code, new Money(47000, 'CZK'), FixedClock::instant());
            $product->translate('cs', 'Krém ' . $code, 'krem-' . $code, 'Popis.');
            $entityManager->persist($product);
        }

        $entityManager->flush();
    }

    #[Test]
    public function every_stage_runs_in_order_for_a_product_page(): void
    {
        $client = self::createClient();
        $this->seedCatalogue('1001');

        $client->request('GET', '/products');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame(['resolve', 'build', 'fetch', 'render'], RecordingPipelineHook::$stagesRun);
    }

    /**
     * The Build stage is where a cache key would be computed — see PipelineCacheKey, which
     * publishes it though nothing consumes it yet — so criteria altered there must still
     * reach the source. A hook that could not change the query would make the
     * stage decorative — and this is the mechanism a plugin uses to narrow a catalogue for
     * a customer group.
     */
    #[Test]
    public function a_build_stage_hook_can_narrow_what_the_source_returns(): void
    {
        $client = self::createClient();
        $this->seedCatalogue('1001', '1002');

        RecordingPipelineHook::$onBuild = static function (PipelineContext $context): void {
            $context->criteria->filterBy('code', '1002');
        };

        $client->request('GET', '/products');

        $page = ResponseBody::json($client->getResponse());

        self::assertSame(['1002'], \array_column($page['products'], 'code'));
    }

    /** No query parameter is called `filter`, so the field is not reported as one that was `given`. */
    #[Test]
    public function an_unknown_filter_field_is_named_without_blaming_a_parameter(): void
    {
        $client = self::createClient();
        $this->seedCatalogue('1001');

        RecordingPipelineHook::$onBuild = static function (PipelineContext $context): void {
            $context->criteria->filterBy('brand', 'acme');
        };

        $client->request('GET', '/products');

        self::assertSame(400, $client->getResponse()->getStatusCode());

        $problem = ResponseBody::json($client->getResponse());

        self::assertSame('/errors/filter-field-unknown', $problem['type']);
        self::assertSame(
            ['expected' => ['allowed' => ['code']], 'filter' => ['field' => 'brand']],
            $problem['metadata'],
        );
    }

    /**
     * The detail endpoint does not run the pipeline: a single product by code has no
     * criteria to resolve and no page to build. Asserted rather than left implicit, so that
     * routing it through the pipeline later is a deliberate change with a failing test,
     * not an accident nobody notices.
     */
    #[Test]
    public function the_detail_endpoint_does_not_run_the_pipeline(): void
    {
        $client = self::createClient();
        $this->seedCatalogue('1001');

        $client->request('GET', '/products/1001');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame([], RecordingPipelineHook::$stagesRun);
    }
}
