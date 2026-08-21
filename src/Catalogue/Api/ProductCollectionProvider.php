<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Api\Problem\MultipleProblems;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Catalogue\Api\Exception\CurrencyNotPriced;
use Ajajaj\Catalogue\Api\Exception\InvalidQueryParameter;
use Ajajaj\Catalogue\Api\Exception\UnknownFilterField;
use Ajajaj\Catalogue\Api\Exception\UnknownQueryParameter;
use Ajajaj\Catalogue\Api\Exception\UnknownSortField;
use Ajajaj\Catalogue\Api\Exception\UnreadableCursor;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Projection\ProjectedContexts;
use Ajajaj\Catalogue\Projection\ProjectedField;
use Ajajaj\Catalogue\Projection\ProjectionCoordinates;
use Ajajaj\Catalogue\Source\CountMode;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Catalogue\Source\InvalidCursor;
use Ajajaj\Catalogue\Source\ProductSource;
use Ajajaj\Catalogue\Source\Range;
use Ajajaj\Catalogue\Source\ResolvedFilter;
use Ajajaj\Catalogue\Source\SortDirection;
use Ajajaj\Catalogue\Source\UnknownCriteriaField;
use Ajajaj\Pipeline\Pipeline;
use Ajajaj\Pipeline\PipelineContext;
use Ajajaj\Pipeline\PipelineStage;
use Ajajaj\Pricing\Price\PriceContext;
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
    private const array ACCEPTED_PARAMETERS = [
        'limit',
        'after',
        'sort',
        'direction',
        'countMode',
        'currency',
        'availability',
        'priceMin',
        'priceMax',
    ];

    public function __construct(
        private ProductSource $productSource,
        private ProductPresenter $presenter,
        private ProjectedContexts $projectedContexts,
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
            currency: $this->requestedCurrency($request),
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
        $priceRange = $this->requestedPriceRange($request, $problems);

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

        if ($priceRange !== null) {
            $currency = $this->requestedCurrency($request);

            // Refused here rather than left to the empty page it would otherwise produce.
            // The projection holds no row at an unpriced currency's coordinate, so the band
            // would match nothing and answer 200 with an empty catalogue — and the presenter,
            // which is what raises the 406, only ever runs over products the filter kept. So
            // adding a price bound would silently turn this endpoint's own refusal into
            // "nothing costs that", which is a different and wrong answer to a client that
            // asked in a currency this shop does not price in. Unfiltered, `/products?
            // currency=EUR` already 406s; this keeps the two agreeing.
            if (!\in_array($currency, $this->pricedCurrencies(), true)) {
                throw new CurrencyNotPriced(
                    $currency,
                    \sprintf('This shop does not price in %s, so it cannot filter by a price in it.', $currency),
                );
            }

            $criteria->filterByResolved(ResolvedFilter::inRange(
                ProjectedField::PriceGross,
                // The coordinate is what stops the bound being compared against the wrong
                // currency's minor units. `priceMax=500` means 500 of whatever `currency`
                // named, and the projection holds one row per currency — so reading it at
                // this coordinate is what makes the two agree by construction rather than
                // by both happening to mean CZK.
                ProjectionCoordinates::forCurrency($currency),
                $priceRange,
            ));
        }

        return $criteria;
    }

    /**
     * The currency this request prices in — the one the client named, or the shop's own.
     *
     * A method rather than the expression repeated, because two things now read it and they
     * must never disagree: the presenter renders every price in it, and the price filter's
     * coordinate selects which currency's projected rows the bounds are compared against.
     * Two copies would agree today and diverge the first time either gained a fallback,
     * producing a listing filtered in one currency and displayed in another — the exact
     * mismatch the coordinate exists to prevent, reintroduced one layer up.
     */
    private function requestedCurrency(?Request $request): string
    {
        return $request?->query->getString('currency') ?: $this->defaultCurrency;
    }

    /**
     * Which currencies a price band may be asked in.
     *
     * Read from `ProjectedContexts` — the service that decides which coordinates the
     * projection covers — rather than from configuration a second time. That is what keeps
     * the answer true by construction: a currency this returns is one the projector wrote
     * rows for, so a band in it can actually match something, and a currency it omits has no
     * rows and could only ever produce the empty page this check exists to prevent.
     *
     * @return list<string>
     */
    private function pricedCurrencies(): array
    {
        return \array_map(
            static fn(PriceContext $context): string => $context->currency,
            $this->projectedContexts->priceContexts(),
        );
    }

    /**
     * The price bounds a client asked for, or null if it asked for neither.
     *
     * **Two parameters rather than one `price=100..500` range syntax.** The deciding reason is
     * the error vocabulary rather than looks: each bound is its own parameter, so a bad one
     * publishes `given.parameter: "priceMin"` and a client can highlight the field the user
     * actually typed in. A packed range can only ever blame the whole string, and would need
     * its own grammar — and its own problem type for a malformed one — to say which half was
     * wrong. Separate bounds also compose with the `InvalidQueryParameter` machinery already
     * validating every other parameter here, rather than adding a second way to be invalid.
     *
     * **Minor units, matching the DTO's `price`.** `priceMax=50000` is 500,00 Kč. Never a
     * decimal: `Money` refuses floats precisely because 0.1 + 0.2 is not 0.3, and accepting
     * `499.99` here would reintroduce that at the API boundary — the one place a client's
     * rounding and ours have no way to agree.
     *
     * **Inclusive**, as `Range` documents: "up to 500" includes 500, and bands rendered as
     * 300–600 and 600–900 must not leave 600 in a gap that hides products.
     *
     * @param list<ProvidesApiProblem&\Throwable> $problems collected, not thrown, so a request
     *                                                      with two bad bounds reports both
     */
    private function requestedPriceRange(Request $request, array &$problems): ?Range
    {
        $minimum = $this->priceBound($request, 'priceMin', $problems);
        $maximum = $this->priceBound($request, 'priceMax', $problems);

        if ($minimum === null && $maximum === null) {
            return null;
        }

        // A bound that failed to parse is already a problem, and pairing it with the one that
        // did parse would build a half-range the client never asked for — narrower than the
        // request, and about to be thrown away anyway when the problems are raised.
        if ($problems !== []) {
            return null;
        }

        if ($minimum !== null && $maximum !== null && $minimum > $maximum) {
            // Refused rather than swapped or emptied. Swapping answers a question the client
            // did not ask; an empty page looks like a catalogue with nothing in that band,
            // which is exactly the wrong conclusion to hand someone debugging their own
            // slider. Reported against `priceMin` because that is the bound a client moves to
            // fix it, with both published in `expected` so it can see the pair it sent.
            $problems[] = new InvalidQueryParameter(
                'priceMin',
                $minimum,
                ['maximum' => $maximum],
                \sprintf('priceMin must not exceed priceMax, got %d and %d.', $minimum, $maximum),
            );

            return null;
        }

        return Range::between($minimum, $maximum);
    }

    /**
     * One bound, parsed strictly, or null when the client sent none.
     *
     * **Not `query->getInt()`**, which is the trap this method exists for: it casts, so
     * `priceMax=abc` arrives as 0 and silently filters the catalogue to nothing free, while
     * `priceMax=50.5` truncates to 50 and answers a question about a different price. Both
     * return 200 with a plausible page, which is the failure this API refuses everywhere
     * else. The raw string is checked instead, and anything that is not a whole number is
     * reported.
     *
     * Negative bounds are refused rather than clamped for the same reason `limit` is: a
     * client asking for a price under -1 has a bug, and answering it politely hides that.
     *
     * @param list<ProvidesApiProblem&\Throwable> $problems
     */
    private function priceBound(Request $request, string $parameter, array &$problems): ?int
    {
        $raw = $request->query->getString($parameter);

        if ($raw === '') {
            return null;
        }

        // Digits only, so a leading `+`, a decimal point and any stray whitespace are all
        // refused by the same check rather than each needing its own. `ctype_digit` on a
        // non-empty string is exactly "a non-negative whole number", which is what a price in
        // minor units is.
        if (!\ctype_digit($raw)) {
            $problems[] = new InvalidQueryParameter(
                $parameter,
                $raw,
                ['minimum' => 0],
                \sprintf(
                    '%s must be a whole number of minor units — 50000 for 500,00 Kč — got "%s".',
                    $parameter,
                    $raw,
                ),
            );

            return null;
        }

        return (int) $raw;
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
