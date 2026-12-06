# Write a pipeline hook

The product listing, `GET /products`, runs through four stages, and a hook is a class that acts at
one of them. This guide writes one that hides products nobody can buy from visitors who are not
signed in, while anyone signed in still sees the whole listing.

A lookup by code, `GET /products/{code}`, does not run the pipeline yet, so no hook can hide a
product from it.

## Pick the stage

| Stage | What is known | Use it to |
|---|---|---|
| `Resolve` | the request has been understood; nothing has been queried | add or change criteria from the request |
| `Build` | the criteria are final and about to reach the source | narrow the result set one last time |
| `Fetch` | the source has answered with identifiers | look at what matched |
| `Render` | the response resources are assembled | reshape each resource |

Hiding products narrows the set, so it belongs in `Build`. It must never happen in `Render`: the
cursor and the total are computed before that stage, so a hook that drops a resource there makes
a client following the cursor silently skip it. Development and test environments refuse a
`Render` hook that changes how many resources a page has; one that swaps a resource for another
is not caught, and is just as wrong.

## Write the class

<!-- snippet: tests/Docs/Example/Pipeline/HideUnsellableFromAnonymousPipelineHook.php -->
```php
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
```

What each part promises:

- **`name()`** is what other hooks order themselves against, so keep it stable. It is not the
  class name on purpose: a plugin that decorates your hook keeps the name, and every constraint
  pointing at it still holds.
- **`after()` and `before()`** name hooks this one must run after or before. A name nobody
  registered is ignored, so you may order yourself against a plugin that is not installed. There
  is no numeric priority.
- **`isDeterministic()`** says the same context always gives the same result. Answer `false` if the
  hook reads the clock, a session or a remote service. Core caches no listing yet; this is the flag
  a cache will read, and one `false` will make the whole response uncacheable. Reading the viewer
  is fine: the cache key core defines for that cache, `PipelineCacheKey`, includes who is asking.
- **`handle()`** changes the context in place and returns nothing. To let only some signed-in
  viewers through, ask for a permission with `$context->viewer->may(…)` instead of
  `isAuthenticated()`. The context is the only state a
  request has: the kernel stays resident between requests, so a property on the hook itself would
  carry one customer's request into the next. Keep the class `readonly`.

It filters through `filterByResolved()`, never `filterBy()`: availability is what the availability
resolver answers, and the column on the variant is only one resolver's input. A filter on the
column would agree with the product page only until someone replaces that resolver, the way
[the availability guide](answer-availability-from-elsewhere.md) does.

## Register it

<!-- snippet: tests/Docs/Example/Pipeline/services.yaml -->
```yaml
services:
    app.catalogue.hide_unsellable_from_anonymous_pipeline_hook:
        class: Ajajaj\Tests\Docs\Example\Pipeline\HideUnsellableFromAnonymousPipelineHook
        tags: [ 'ajajaj.pipeline.hook' ]
```

The tag is the whole registration. A services file that sets `_instanceof` for `PipelineHook`, as
core's own does, tags every hook it defines without writing the tag out.

## Check it

The test beside the example shows what is worth asserting: build a `PipelineContext` for each kind
of viewer, run `handle()`, and look at the criteria. It needs no kernel and no database.
