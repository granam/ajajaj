<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs\Example\Pipeline;

use Ajajaj\Catalogue\Projection\ProjectedField;
use Ajajaj\Catalogue\Projection\ProjectionCoordinates;
use Ajajaj\Catalogue\Source\ResolvedFilter;
use Ajajaj\Pipeline\PipelineContext;
use Ajajaj\Pipeline\PipelineHook;
use Ajajaj\Pipeline\PipelineStage;
use Ajajaj\Stock\Availability\Availability;

readonly class HideUnsellableFromAnonymousPipelineHook implements PipelineHook
{
    public function stage(): PipelineStage
    {
        return PipelineStage::Build;
    }

    public function name(): string
    {
        return 'hide_unsellable_from_anonymous';
    }

    public function after(): array
    {
        return [];
    }

    public function before(): array
    {
        return [];
    }

    public function isDeterministic(): bool
    {
        return true;
    }

    public function handle(PipelineContext $context): void
    {
        if ($context->viewer->isAuthenticated()) {
            return;
        }

        $sellable = \array_filter(
            Availability::cases(),
            static fn(Availability $availability): bool => $availability->isSellable(),
        );

        $context->criteria->filterByResolved(ResolvedFilter::anyOf(
            ProjectedField::Availability,
            ProjectionCoordinates::none(),
            \array_values(\array_map(
                static fn(Availability $availability): string => $availability->value,
                $sellable,
            )),
        ));
    }
}
