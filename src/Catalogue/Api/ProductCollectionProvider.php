<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Api\Problem\MultipleProblems;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Catalogue\Api\Exception\InvalidQueryParameter;
use Ajajaj\Catalogue\Api\Exception\UnknownFilterField;
use Ajajaj\Catalogue\Api\Exception\UnknownQueryParameter;
use Ajajaj\Catalogue\Api\Exception\UnknownSortField;
use Ajajaj\Catalogue\Api\Exception\UnreadableCursor;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Projection\ProjectedField;
use Ajajaj\Catalogue\Projection\ProjectionCoordinates;
use Ajajaj\Catalogue\Source\CountMode;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Catalogue\Source\InvalidCursor;
use Ajajaj\Catalogue\Source\ProductSource;
use Ajajaj\Catalogue\Source\ResolvedFilter;
use Ajajaj\Catalogue\Source\SortDirection;
use Ajajaj\Catalogue\Source\UnknownCriteriaField;
use Ajajaj\Pipeline\Pipeline;
use Ajajaj\Pipeline\PipelineContext;
use Ajajaj\Pipeline\PipelineStage;
use Ajajaj\Stock\Availability\Availability;
use ApiPlatform\Metadata\Operation as OperationMetadata;
use ApiPlatform\State\ProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The first endpoint to run the whole pipeline, and the reason it exists.
 *
 * Resolve → Build → Fetch → Render, with hooks between each. Nothing in this class knows
 * what a hook might do: a plugin can narrow the criteria for a customer group at Resolve,
 * swap the source's answer at Fetch, or add a field at Render, and this code is unchanged.
 *
 * The stages are separated by *what is knowable*, not by convenience — at Build the
 * criteria are final but nothing has been queried, which is the only moment a cache key
 * can be computed before paying for the query.
 *
 * @implements ProviderInterface<ProductCollectionResource>
 */
final readonly class ProductCollectionProvider implements ProviderInterface
{
    private const int MAXIMUM_LIMIT = 100;

    /**
     * Every query parameter this endpoint accepts.
     *
     * **This list is complete, and structurally so** — not because someone audited the
     * codebase. `PipelineContext` carries only criteria, locale and currency, so a hook
     * cannot read the request at all; this provider is by construction the only thing that
     * reads a query parameter here. The day a plugin needs one, it declares it and the
     * accepted set becomes the union of declarations rather than this constant.
     *
     * Kept beside the code that reads them: a parameter added below and forgotten here
     * would be refused before it could be read, which fails loudly rather than silently.
     *
     * That covers this constant against the parsing, and nothing else — the documented list
     * lives in `ProductResource` and would drift from this one in silence, since a parameter
     * accepted but undocumented works perfectly while a client generated from the spec
     * cannot reach it. `ApiMatchesDocumentationTest` is what ties the two together.
     */
    private const array ACCEPTED_PARAMETERS = ['limit', 'after', 'sort', 'direction', 'countMode', 'currency', 'availability'];

    public function __construct(
        private ProductSource $productSource,
        private ProductPresenter $presenter,
        private EntityManagerInterface $entityManager,
        private Pipeline $pipeline,
        private RequestStack $requestStack,
        private string $defaultLocale,
        private string $defaultCurrency,
    ) {}

    public function provide(OperationMetadata $operation, array $uriVariables = [], array $context = []): ProductCollectionResource
    {
        $request = $this->requestStack->getCurrentRequest();

        $pipelineContext = new PipelineContext(
            criteria: $this->criteriaFrom($request),
            locale: $request?->getPreferredLanguage() ?? $this->defaultLocale,
            currency: $request?->query->getString('currency') ?: $this->defaultCurrency,
        );

        $this->pipeline->run(PipelineStage::Resolve, $pipelineContext);
        $this->pipeline->run(PipelineStage::Build, $pipelineContext);

        try {
            $pipelineContext->setMatches($this->productSource->matching($pipelineContext->criteria));
        } catch (UnknownCriteriaField $unknownField) {
            // 400, not 500: the client named a field we do not offer. Answering 500 would
            // blame the server for a request it correctly refused, and would bury genuine
            // faults among them.
            //
            // Sort and filter are separate types because the client's remedy differs, and
            // each publishes its own allowed set.
            throw $unknownField->isSort
                ? new UnknownSortField($unknownField->field, $unknownField->allowed, $unknownField)
                : new UnknownFilterField($unknownField->field, $unknownField->allowed, $unknownField);
        } catch (InvalidCursor $badCursor) {
            throw new UnreadableCursor($badCursor->getMessage(), $badCursor);
        }

        $this->pipeline->run(PipelineStage::Fetch, $pipelineContext);

        $matches = $pipelineContext->matches();

        $pipelineContext->setResources($this->presenter->present(
            $this->loadInMatchedOrder($matches->ids()),
            $pipelineContext->locale,
            $pipelineContext->currency,
        ));

        $this->pipeline->run(PipelineStage::Render, $pipelineContext);

        return new ProductCollectionResource(
            products: $this->productResources($pipelineContext->resources()),
            next: $matches->nextAfter,
            total: $matches->total,
            totalIsExact: $matches->totalIsExact,
        );
    }

    /**
     * The pipeline carries resources as `list<object>` because a Render hook may replace
     * them with anything it likes. This endpoint publishes a product collection, so what
     * comes back out has to be checked rather than assumed — a hook substituting some
     * other resource is a wiring mistake, and one that would otherwise surface as a
     * serialization error a long way from its cause.
     *
     * @param list<object> $resources
     *
     * @return list<ProductResource>
     */
    private function productResources(array $resources): array
    {
        foreach ($resources as $resource) {
            if (!$resource instanceof ProductResource) {
                throw new \LogicException(\sprintf(
                    'The Render stage produced %s; this endpoint publishes %s.',
                    \get_debug_type($resource),
                    ProductResource::class,
                ));
            }
        }

        /** @var list<ProductResource> $resources */
        return $resources;
    }

    /**
     * Loads the matched products, restoring the order the source returned them in.
     *
     * A WHERE IN loses that order — the database is free to return matched rows however it
     * likes — so re-sorting here is what keeps "relevance" meaningful once the source is
     * OpenSearch rather than SQL. Ordering in PHP costs nothing at page size and avoids a
     * CASE expression the OpenSearch implementation could not produce.
     *
     * @param list<string> $ids
     *
     * @return list<Product>
     */
    private function loadInMatchedOrder(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $products = $this->entityManager
            ->getRepository(Product::class)
            ->findBy(['id' => $ids]);

        $byId = [];

        foreach ($products as $product) {
            $byId[(string) $product->getId()] = $product;
        }

        $ordered = [];

        foreach ($ids as $id) {
            // A match with no row is skipped rather than fatal: an OpenSearch index can
            // legitimately name a product deleted a moment ago, and one stale identifier
            // should cost that row, not the page.
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
    }

    /**
     * One problem per parameter name this endpoint does not accept.
     *
     * Collected rather than thrown, so a request with two typos reports both — the same
     * reasoning as the value checks below.
     *
     * @return list<UnknownQueryParameter>
     */
    private function unknownParameters(Request $request): array
    {
        $unknown = [];

        foreach (\array_keys($request->query->all()) as $parameter) {
            if (!\in_array($parameter, self::ACCEPTED_PARAMETERS, true)) {
                $unknown[] = new UnknownQueryParameter((string) $parameter, self::ACCEPTED_PARAMETERS);
            }
        }

        return $unknown;
    }

    /**
     * Every parameter is checked before anything is thrown.
     *
     * Failing on the first meant `?limit=5000&countMode=maybe` reported only `limit`, so a client
     * fixing what it was told still got a 400 — once per mistake, a round trip each. The
     * failures are collected and published together, as `errors`, which is the member RFC
     * 9457 defines for exactly this.
     */
    private function criteriaFrom(?Request $request): Criteria
    {
        if ($request === null) {
            return new Criteria();
        }

        /** @var list<ProvidesApiProblem&\Throwable> $problems */
        $problems = $this->unknownParameters($request);

        $limit = $request->query->getInt('limit', 30);

        if ($limit < 1 || $limit > self::MAXIMUM_LIMIT) {
            // Refused rather than clamped: silently returning 100 rows to a client that
            // asked for 5000 looks like the whole answer, and its paging logic never learns
            // otherwise.
            $problems[] = new InvalidQueryParameter(
                'limit',
                $limit,
                ['minimum' => 1, 'maximum' => self::MAXIMUM_LIMIT],
                \sprintf('limit must be between 1 and %d, got %d.', self::MAXIMUM_LIMIT, $limit),
            );
        }

        $allowedCounts = \array_column(CountMode::cases(), 'value');
        $requestedCount = $request->query->getString('countMode', 'none');
        $countMode = CountMode::tryFrom($requestedCount);

        if ($countMode === null) {
            $problems[] = new InvalidQueryParameter(
                'countMode',
                $requestedCount,
                ['allowed' => $allowedCounts],
                \sprintf('count must be one of: %s.', \implode(', ', $allowedCounts)),
            );
        }

        $allowedDirections = \array_column(SortDirection::cases(), 'value');

        // Validated even when no sort field was given. Doing it inside the sort branch
        // meant `?direction=sideways` alone returned 200 with the value silently dropped —
        // the exact "unknown parameter accepted quietly" failure this API refuses
        // everywhere else.
        $requestedDirection = $request->query->getString('direction', 'asc');
        $direction = SortDirection::tryFrom($requestedDirection);

        if ($direction === null) {
            $problems[] = new InvalidQueryParameter(
                'direction',
                $requestedDirection,
                ['allowed' => $allowedDirections],
                \sprintf('direction must be one of: %s.', \implode(', ', $allowedDirections)),
            );
        }

        $availabilities = $this->requestedAvailabilities($request, $problems);

        // One failure stays one problem. Wrapping it would make every client unwrap a
        // single-element array forever, for the common case.
        if (\count($problems) === 1) {
            throw $problems[0];
        }

        if ($problems !== []) {
            throw new MultipleProblems($problems);
        }

        // Both are non-null here: a value that failed tryFrom() added a problem above, and
        // no problem reaches this line unthrown. Stated as a guard rather than an
        // assertion so the impossible case has a defined outcome instead of being
        // stripped with assertions off.
        if ($countMode === null || $direction === null) {
            throw new \LogicException('An unparseable parameter must have been reported as a problem.');
        }

        $criteria = new Criteria(
            limit: $limit,
            after: $request->query->getString('after') ?: null,
            countMode: $countMode,
        );

        $sortField = $request->query->getString('sort');

        if ($sortField !== '') {
            $criteria->sortBy($sortField, $direction);
        }

        if ($availabilities !== []) {
            // Through filterByResolved(), never filterBy(): what a client asks for is the
            // *resolved* availability, and the column behind it is only the flag resolver's
            // input. Filtering the column would agree with the product page exactly as long
            // as that resolver stays a passthrough, and disagree silently afterwards
            // (docs/projection.md).
            $criteria->filterByResolved(ResolvedFilter::anyOf(
                ProjectedField::Availability,
                // Availability varies with nothing today, so it is projected at the empty
                // coordinate — which is a coordinate, not a special case. When stock becomes
                // per-location this is where the location goes, and the filter reads the same.
                ProjectionCoordinates::none(),
                $availabilities,
            ));
        }

        return $criteria;
    }

    /**
     * The availability states a client asked for, or none if it asked for nothing.
     *
     * **Comma-separated, and multi-select by nature.** `?availability=in_stock,on_backorder`
     * is a union, because that is what ticking two boxes of one facet means everywhere; an
     * equality filter would make it two requests a client has to merge itself.
     *
     * **No default.** An empty parameter filters nothing, so `GET /products` keeps returning
     * the whole catalogue. A storefront wanting sellable-only asks for it — the reverse, a
     * default that hides rows, is a trap for every integration and export that never thinks
     * to ask, and it makes "how many products are there" quietly unanswerable.
     *
     * Named for the published enum rather than for a boolean: `?available=true` reads well
     * today and cannot survive `on_backorder`, which is sellable without being in stock. The
     * four cases are already published on the product DTO precisely so a client handles them.
     *
     * @param list<ProvidesApiProblem&\Throwable> $problems collected, not thrown, so a
     *                                                      request with two mistakes reports
     *                                                      both
     *
     * @return list<string>
     */
    private function requestedAvailabilities(Request $request, array &$problems): array
    {
        $requested = $request->query->getString('availability');

        if ($requested === '') {
            return [];
        }

        $allowed = \array_column(Availability::cases(), 'value');

        $states = [];

        foreach (\explode(',', $requested) as $state) {
            // Trimmed because `in_stock, out_of_stock` is what a human writes and the space
            // is not part of the value. Not case-folded: these are enum values, and matching
            // `IN_STOCK` would publish a second spelling nothing else in the API accepts.
            $state = \trim($state);

            // A separator artefact, not a state anyone asked for: `in_stock,` is what a
            // client's own join produces, and refusing it would reject a request that names
            // exactly one valid state. Reporting it instead would publish `given.value: ""`,
            // which tells a client highlighting the offending token to highlight nothing —
            // and two of them in `,` would publish one mistake as two indistinguishable
            // members of `errors`, which is reserved for genuinely distinct failures.
            //
            // Inside the loop rather than a guard on the whole string, because an empty
            // component appears between two commas as readily as at either end.
            if ($state === '') {
                continue;
            }

            if (Availability::tryFrom($state) === null) {
                $problems[] = new InvalidQueryParameter(
                    'availability',
                    $state,
                    ['allowed' => $allowed],
                    \sprintf(
                        'availability must be one of: %s. Separate several with commas.',
                        \implode(', ', $allowed),
                    ),
                );

                continue;
            }

            // Deduplicated, so `?availability=in_stock,in_stock` is one accepted value rather
            // than a repeated IN member. Values, not keys, because the filter takes a list.
            if (!\in_array($state, $states, true)) {
                $states[] = $state;
            }
        }

        return $states;
    }
}
