<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs\Example\Pipeline;

use Ajajaj\Authorization\Viewer\Viewer;
use Ajajaj\Catalogue\Projection\ProjectedField;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Pipeline\PipelineContext;
use Ajajaj\Tests\Docs\Example\ExampleServices;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

class HideUnsellableFromAnonymousPipelineHookTest extends TestCase
{
    private function contextFor(Viewer $viewer): PipelineContext
    {
        return new PipelineContext(new Criteria(), 'cs', 'CZK', $viewer);
    }

    #[Test]
    public function an_anonymous_viewer_sees_only_what_can_be_sold(): void
    {
        $context = $this->contextFor(Viewer::anonymous());

        new HideUnsellableFromAnonymousPipelineHook()->handle($context);

        $filters = $context->criteria->resolvedFilters();
        self::assertCount(1, $filters);
        self::assertSame(ProjectedField::Availability, $filters[0]->field);
        self::assertSame(['in_stock', 'on_backorder', 'pre_order'], $filters[0]->anyOf);
    }

    #[Test]
    public function a_signed_in_viewer_sees_everything(): void
    {
        $context = $this->contextFor(Viewer::authenticated(Uuid::v7(), []));

        new HideUnsellableFromAnonymousPipelineHook()->handle($context);

        self::assertSame([], $context->criteria->resolvedFilters());
    }

    #[Test]
    public function its_configuration_registers_it_as_a_hook(): void
    {
        $container = ExampleServices::load(__DIR__ . '/services.yaml');

        self::assertSame(
            ['app.catalogue.hide_unsellable_from_anonymous_pipeline_hook'],
            \array_keys($container->findTaggedServiceIds('ajajaj.pipeline.hook')),
        );
        $container->compile();
    }
}
