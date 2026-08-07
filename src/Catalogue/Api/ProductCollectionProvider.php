<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Source\CountMode;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Catalogue\Source\InvalidCursor;
use Ajajaj\Catalogue\Source\ProductSource;
use Ajajaj\Catalogue\Source\SortDirection;
use Ajajaj\Catalogue\Source\UnknownCriteriaField;
use Ajajaj\Pipeline\Pipeline;
use Ajajaj\Pipeline\PipelineContext;
use Ajajaj\Pipeline\PipelineStage;
use ApiPlatform\Metadata\Operation as OperationMetadata;
use ApiPlatform\State\ProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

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
    private const MAXIMUM_LIMIT = 100;

    public function __construct(
        private ProductSource $productSource,
        private ProductPresenter $presenter,
        private EntityManagerInterface $entityManager,
        private Pipeline $pipeline,
        private RequestStack $requestStack,
        private string $defaultLocale,
        private string $defaultCurrency,
    ) {
    }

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
        } catch (UnknownCriteriaField|InvalidCursor $badRequest) {
            // 400, not 500: the client named a field or sent a cursor we do not offer.
            // Answering 500 would blame the server for a request it correctly refused, and
            // would bury genuine faults among them.
            throw new BadRequestHttpException($badRequest->getMessage(), $badRequest);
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
            products: \array_values($pipelineContext->resources()),
            next: $matches->nextAfter,
            total: $matches->total,
        );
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

    private function criteriaFrom(?Request $request): Criteria
    {
        if ($request === null) {
            return new Criteria();
        }

        $limit = $request->query->getInt('limit', 30);

        if ($limit < 1 || $limit > self::MAXIMUM_LIMIT) {
            // Refused rather than clamped: silently returning 100 rows to a client that
            // asked for 5000 looks like the whole answer, and its paging logic never learns
            // otherwise.
            throw new BadRequestHttpException(\sprintf(
                'limit must be between 1 and %d, got %d.',
                self::MAXIMUM_LIMIT,
                $limit,
            ));
        }

        $countMode = CountMode::tryFrom($request->query->getString('count', 'none'))
            ?? throw new BadRequestHttpException(\sprintf(
                'count must be one of: %s.',
                \implode(', ', \array_column(CountMode::cases(), 'value')),
            ));

        $criteria = new Criteria(
            limit: $limit,
            after: $request->query->getString('after') ?: null,
            countMode: $countMode,
        );

        $sortField = $request->query->getString('sort');

        if ($sortField !== '') {
            $direction = SortDirection::tryFrom($request->query->getString('direction', 'asc'))
                ?? throw new BadRequestHttpException('direction must be asc or desc.');

            $criteria->sortBy($sortField, $direction);
        }

        return $criteria;
    }
}
