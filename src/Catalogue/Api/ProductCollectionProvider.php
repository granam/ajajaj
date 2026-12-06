<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameterRegistry;
use Ajajaj\Authorization\Viewer\ViewerResolver;
use Ajajaj\Catalogue\Api\Exceptions\CurrencyNotPriced;
use Ajajaj\Catalogue\Api\Exceptions\CursorUnreadable;
use Ajajaj\Catalogue\Api\Exceptions\FilterFieldUnknown;
use Ajajaj\Catalogue\Api\Exceptions\QueryParameterInvalid;
use Ajajaj\Catalogue\Api\Exceptions\QueryParameterUnknown;
use Ajajaj\Catalogue\Api\Exceptions\SortFieldUnknown;
use Ajajaj\Catalogue\Api\QueryParameter\ParameterShapes;
use Ajajaj\Catalogue\Api\QueryParameter\ParsingLosses;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Projection\ProjectedContexts;
use Ajajaj\Catalogue\Projection\ProjectedField;
use Ajajaj\Catalogue\Projection\ProjectionCoordinates;
use Ajajaj\Catalogue\Source\CountMode;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Catalogue\Source\Exceptions\CriteriaFieldUnknown;
use Ajajaj\Catalogue\Source\Exceptions\CursorInvalid;
use Ajajaj\Catalogue\Source\ProductSource;
use Ajajaj\Catalogue\Source\Range;
use Ajajaj\Catalogue\Source\ResolvedFilter;
use Ajajaj\Catalogue\Source\SortDirection;
use Ajajaj\Catalogue\Translation\RequestedLocale;
use Ajajaj\Exceptions\RequestHasSeveralProblems;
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
 * can be computed before paying for the query. {@see PipelineCacheKey} is that key, and
 * nothing computes it yet: it is published so that whoever adds a cache cannot leave the
 * viewer out of it, which would serve one customer's catalogue to another.
 *
 * @implements ProviderInterface<ProductCollectionResource>
 */
readonly class ProductCollectionProvider implements ProviderInterface
{
    public function __construct(
        private ProductSource $productSource,
        private ProductPresenter $presenter,
        private ProjectedContexts $projectedContexts,
        private EntityManagerInterface $entityManager,
        private Pipeline $pipeline,
        private RequestStack $requestStack,
        private QueryParameterRegistry $queryParameters,
        private ParameterShapes $parameterShapes,
        private ParsingLosses $parsingLosses,
        private ViewerResolver $viewerResolver,
        private RequestedLocale $requestedLocale,
        private string $defaultCurrency,
    ) {}

    public function provide(OperationMetadata $operation, array $uriVariables = [], array $context = []): ProductCollectionResource
    {
        $request = $this->requestStack->getCurrentRequest();

        $pipelineContext = new PipelineContext(
            criteria: $this->criteriaFrom($request),
            locale: $this->requestedLocale->of($request),
            currency: $this->requestedCurrency($request),
            // Through the interface rather than by reading the token here, so a plugin can
            // re-point what a viewer *is* — a B2B storefront adding the customer's group, an
            // integration resolving a machine account — without this class changing.
            viewer: $this->viewerResolver->resolve(),
        );

        $this->pipeline->run(PipelineStage::Resolve, $pipelineContext);
        $this->pipeline->run(PipelineStage::Build, $pipelineContext);

        try {
            $pipelineContext->setMatches($this->productSource->matching($pipelineContext->criteria));
        } catch (CriteriaFieldUnknown $unknownField) {
            // 400, not 500: the client named a field we do not offer. Answering 500 would
            // blame the server for a request it correctly refused, and would bury genuine
            // faults among them.
            //
            // Sort and filter are separate types because the client's remedy differs, and
            // each publishes its own allowed set.
            throw $unknownField->isSort
                ? new SortFieldUnknown($unknownField->field, $unknownField->allowed, $unknownField)
                : new FilterFieldUnknown($unknownField->field, $unknownField->allowed, $unknownField);
        } catch (CursorInvalid $badCursor) {
            throw new CursorUnreadable($badCursor->getMessage(), $badCursor);
        }

        $this->pipeline->run(PipelineStage::Fetch, $pipelineContext);

        $matches = $pipelineContext->matches();

        $pipelineContext->setResources($this->presenter->presentMany(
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
     * them with a different type. This endpoint publishes a product collection, so what
     * comes back out has to be checked rather than assumed — a hook substituting some
     * other resource is a wiring mistake, and one that would otherwise surface as a
     * serialization error a long way from its cause.
     *
     * It may replace them one for one, but not add or remove any: `next` and `total` below
     * are read from `$matches`, captured before Render ran. OrderedPipeline enforces the
     * count; this checks the type.
     *
     * The count it enforces is the one *entering* Render, which loadInMatchedOrder() may
     * already have reduced by dropping a matched id with no row. So this closes the seam a
     * plugin can reach, not the whole gap between `$matches` and what is served.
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
     * The accepted set is the union of what every module declared for this operation, so a
     * plugin adding one does not edit this class. What it cannot do is add a name without
     * also documenting it: the same registry answers `/openapi`.
     *
     * @return list<QueryParameterUnknown>
     */
    private function unknownParameters(Request $request): array
    {
        $accepted = $this->queryParameters->acceptedNames(OperationName::ProductCollection);
        $unknown = [];

        foreach ($request->query->all() as $parameter => $value) {
            // `declaresInEitherShape()`, not `accepts()`: a name whose *other* spelling this
            // operation takes is a known parameter in the wrong shape, which the shape check
            // reports with the spelling to use. Calling it unknown too answered one mistake
            // with two problems and offered the wrong remedy: pick another name.
            if ($this->queryParameters->declaresInEitherShape(OperationName::ProductCollection, (string) $parameter)) {
                continue;
            }

            // Spelled as the client wrote it, through the same rule the shape check uses:
            // the accepted set published beside this is in wire spellings, so telling a
            // client that wrote `bogus[]` that `bogus` is unknown — next to names like
            // `availability[]` — invites it to conclude the brackets were the problem. One
            // implementation rather than a second copy here, which had already drifted into
            // reporting `bogus[]` for a `?bogus[foo]=x` nobody wrote that way.
            $unknown[] = new QueryParameterUnknown(
                $this->parameterShapes->spellingOf($parameter, $value),
                $accepted,
            );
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

        // Asked before any getString()/getInt() below, which is what the check is for: those
        // throw on a non-scalar value, so an array reaching one of them would end the request
        // in the framework's vocabulary before this endpoint could name a remedy.
        $wrongShapeProblems = $this->parameterShapes->refuseValuesOfWrongShape(
            $request->query->all(),
            OperationName::ProductCollection,
        );

        // A lost value is raised with the shape problems, because every value check below reads
        // what PHP kept; a dropped name nobody declared travels like any other unknown one.
        $lostValueProblems = [];
        $unknownParameters = $this->unknownParameters($request);

        foreach ($this->parsingLosses->refuseInputLostInParsing($request, OperationName::ProductCollection) as $lost) {
            if ($lost instanceof QueryParameterUnknown) {
                $unknownParameters[] = $lost;
            } else {
                $lostValueProblems[] = $lost;
            }
        }

        /** @var list<ProvidesApiProblem&\Throwable> $problems */
        $problems = \array_merge($unknownParameters, $wrongShapeProblems, $lostValueProblems);

        // Raised as soon as any value arrived in the wrong shape, rather than collected
        // onwards with the rest. Every check below reads a value, and a value of the wrong
        // shape would be coerced to one nobody sent — `?limit[]=5` reported as out of range
        // because the array cast to nought, one mistake published as two contradictory
        // problems. An unknown *name* does not block coercion and so is not raised here: it
        // travels with the value failures, which is what lets `?priceMin=6&priceMax=3&bogus=1`
        // report the inverted band and the typo together.
        if ($wrongShapeProblems !== [] || $lostValueProblems !== []) {
            $this->raise($problems);
        }

        $limit = $this->requestedLimit($request, $problems);

        $allowedCounts = \array_column(CountMode::cases(), 'value');
        $requestedCount = $request->query->getString('countMode', 'none');
        $countMode = CountMode::tryFrom($requestedCount);

        if ($countMode === null) {
            $problems[] = new QueryParameterInvalid(
                'countMode',
                $requestedCount,
                ['allowed' => $allowedCounts],
                \sprintf('countMode must be one of: %s.', \implode(', ', $allowedCounts)),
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
            $problems[] = new QueryParameterInvalid(
                'direction',
                $requestedDirection,
                ['allowed' => $allowedDirections],
                \sprintf('direction must be one of: %s.', \implode(', ', $allowedDirections)),
            );
        }

        $availabilities = $this->requestedAvailabilities($request, $problems);
        $priceRange = $this->requestedPriceRange($request, $problems);

        // Asked on whether a bound was *named* rather than on whether it parsed: a price in a
        // currency this shop does not price in is unanswerable either way, and asking only
        // about parsed bounds let any unrelated 400 hide the 406 — a client would fix its
        // `limit`, resend, and only then be told about the currency.
        //
        // Thrown rather than collected, because it is a 406 while the collected problems are
        // 400s: `errors` carries failures that share the envelope's status, and mixing one in
        // would publish an envelope whose status contradicts a member.
        //
        // **But it yields to a parameter name we do not recognise**, which is the one thing
        // that must be answered first. A typo is malformed input, answerable whatever currency
        // was asked for — and letting the 406 win meant `?priceMax=50000&currency=EUR&bogus=1`
        // never mentioned `bogus` while the same typo without a bound did. Whether a client
        // hears about its typo cannot depend on whether it also sent a price.
        if ($unknownParameters === [] && $this->namesAPriceBound($request)) {
            $this->refuseUnpricedCurrency($this->requestedCurrency($request));
        }

        $this->raise($problems);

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

        // Stated whether or not the client named a field, because `direction` is accepted
        // whether or not it did. Applying it only inside this branch meant `?direction=desc`
        // alone returned the catalogue ascending, with a 200 and nothing to say the
        // parameter had been dropped — the same silent wrong answer `?limit=5000` is refused
        // to avoid, reached from the accepted side instead of the refused one.
        //
        // And stated for `asc` too, rather than only when the direction differs from the
        // default: `?direction=asc` and no direction at all are one question, so leaving the
        // sorting empty for one of them would give it a second cache key
        // (PipelineCacheKey folds `sorting()` in) and make a hook see two different criteria
        // for the same request.
        // Compared against '' rather than written as `?:`, because the question is whether the
        // client named a field and `?:` asks whether the field is *falsy*. `?sort=0` is a
        // field we do not have, and the source refuses it — but a falsy test reads it as
        // "none given" and substitutes the default, turning that refusal into a 200 ordered
        // by a field the client never asked for.
        $requestedSort = $request->query->getString('sort');
        $sortField = $requestedSort !== '' ? $requestedSort : Criteria::DEFAULT_SORT_FIELD;

        $criteria->sortBy($sortField, $direction);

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
            $criteria->filterByResolved(ResolvedFilter::inRange(
                ProjectedField::PriceGross,
                // The coordinate is what stops the bound being compared against the wrong
                // currency's minor units. `priceMax=500` means 500 of whatever `currency`
                // named, and the projection holds one row per currency — so reading it at
                // this coordinate is what makes the two agree by construction rather than
                // by both happening to mean CZK.
                ProjectionCoordinates::forCurrency($this->requestedCurrency($request)),
                $priceRange,
            ));
        }

        return $criteria;
    }

    /**
     * A method because it is now asked twice — once before any value is coerced, once after
     * every value has been checked — and the two must agree about how many problems make an
     * envelope. Inlining it a second time is how one of the callers would eventually wrap a
     * single problem the other publishes bare.
     *
     * @param list<ProvidesApiProblem&\Throwable> $problems
     *
     * @throws \Throwable
     */
    private function raise(array $problems): void
    {
        // One failure stays one problem. Wrapping it would make every client unwrap a
        // single-element array forever, for the common case.
        if (\count($problems) === 1) {
            throw $problems[0];
        }

        if ($problems !== []) {
            throw new RequestHasSeveralProblems($problems);
        }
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
     * Whether the client named a price bound at all — however malformed.
     *
     * Presence, not validity, because the currency question is unanswerable either way: a
     * band in a currency this shop does not price in cannot be served whether or not its
     * numbers parsed, and asking only about parsed bounds is what let an unrelated 400 hide
     * the 406.
     */
    private function namesAPriceBound(Request $request): bool
    {
        return $request->query->getString('priceMin') !== ''
            || $request->query->getString('priceMax') !== '';
    }

    /**
     * Refuses a price band in a currency the projection holds no rows for.
     *
     * Without this the band matches nothing, so nothing is presented — and the presenter is
     * what raises the 406. Naming a price would therefore have turned this endpoint's own
     * refusal into 200 and an empty catalogue: "nothing costs that" instead of "we do not
     * price in EUR". Unfiltered, `/products?currency=EUR` already 406s, and the two must
     * agree.
     */
    private function refuseUnpricedCurrency(string $currency): void
    {
        if (\in_array($currency, $this->pricedCurrencies(), true)) {
            return;
        }

        throw new CurrencyNotPriced(
            $currency,
            \sprintf('This shop does not price in %s, so it cannot filter by a price in it.', $currency),
        );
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
     * wrong. Separate bounds also compose with the `QueryParameterInvalid` machinery already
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
        // How many problems the rest of the request already had. The comparison below has to
        // be against *this*, never against `$problems !== []`: the array is shared with every
        // other parameter, so an empty test asks "did anything at all fail" and answers yes
        // for an unrelated `?bogus=1`. The inverted band was then never examined and never
        // reported — one round trip per mistake, which is the exact failure collecting
        // problems exists to prevent.
        $problemsBefore = \count($problems);

        $minimum = $this->priceBound($request, 'priceMin', $problems);
        $maximum = $this->priceBound($request, 'priceMax', $problems);

        if ($minimum === null && $maximum === null) {
            return null;
        }

        // A bound that failed to parse is already a problem, and pairing it with the one that
        // did parse would build a half-range the client never asked for — narrower than the
        // request, and about to be thrown away anyway when the problems are raised.
        if (\count($problems) !== $problemsBefore) {
            return null;
        }

        if ($minimum !== null && $maximum !== null && $minimum > $maximum) {
            // Refused rather than swapped or emptied. Swapping answers a question the client
            // did not ask; an empty page looks like a catalogue with nothing in that band,
            // which is exactly the wrong conclusion to hand someone debugging their own
            // slider. Reported against `priceMin` because that is the bound a client moves to
            // fix it, with the other bound named by its own parameter rather than published as
            // `maximum` — that key means "the largest value this parameter may take", and a
            // client rendering it generically would tell the user their minimum may not exceed
            // 30000, which is not the rule.
            $problems[] = new QueryParameterInvalid(
                'priceMin',
                $minimum,
                ['priceMax' => $maximum],
                \sprintf('priceMin must not exceed priceMax, got %d and %d.', $minimum, $maximum),
            );

            return null;
        }

        return Range::between($minimum, $maximum);
    }

    /**
     * One bound, parsed strictly, or null when the client sent none.
     *
     * A bound is a whole number of *minor units*, so `priceMax=50.5` is refused rather than
     * truncated to 50: `Money` refuses floats because 0.1 + 0.2 is not 0.3, and accepting a
     * decimal here would reintroduce that at the API boundary — the one place a client's
     * rounding and ours have no way to agree.
     *
     * Negative bounds are refused rather than clamped for the same reason `limit` is: a
     * client asking for a price under -1 has a bug, and answering it politely hides that.
     *
     * @param list<ProvidesApiProblem&\Throwable> $problems
     */
    private function priceBound(Request $request, string $parameter, array &$problems): ?int
    {
        return $this->wholeNumber(
            $request,
            $parameter,
            ['minimum' => 0],
            \sprintf('%s must be a whole number of minor units — 50000 for 500,00 Kč', $parameter),
            \sprintf('%s is larger than any price this shop can hold', $parameter),
            $problems,
        );
    }

    /**
     * The page size, parsed as strictly as a price bound and reported in the same vocabulary.
     *
     * **Not `query->getInt()`**, which is what this endpoint used to read it with. That method
     * throws on anything `filter_var` will not take as an int, and it throws *before* the range
     * check below can build a `QueryParameterInvalid` — so `?limit=abc` left this endpoint's
     * vocabulary entirely and answered the framework's generic `bad-request`, with an empty
     * `metadata` and a `detail` naming a PHP filter flag. The status was right and the remedy
     * was missing, which made the endpoint validate a price bound more carefully than its own
     * page size.
     *
     * @param list<ProvidesApiProblem&\Throwable> $problems collected, not thrown, so a request
     *                                                      with two mistakes reports both
     */
    private function requestedLimit(Request $request, array &$problems): int
    {
        $expected = ['minimum' => 1, 'maximum' => Criteria::MAXIMUM_LIMIT];

        $limit = $this->wholeNumber(
            $request,
            'limit',
            $expected,
            \sprintf('limit must be a whole number between 1 and %d', Criteria::MAXIMUM_LIMIT),
            \sprintf('limit must be between 1 and %d', Criteria::MAXIMUM_LIMIT),
            $problems,
        );

        // A client sending `?limit=` has set no page size rather than made a mistake — it is
        // what an unset control serialises to — so it gets the default. This is a change in
        // what the endpoint answers: `getInt()` read an empty value as nought and refused it
        // as out of range, via a message about a filter flag the client could not act on.
        // It joins the larger of the two groups this endpoint already had — `sort`,
        // `currency` and the price bounds all read an empty value as unset, while `countMode`
        // and `direction` refuse one, and those two are the outliers.
        if ($limit === null) {
            return Criteria::DEFAULT_LIMIT;
        }

        if ($limit < 1 || $limit > Criteria::MAXIMUM_LIMIT) {
            // Refused rather than clamped: silently returning 100 rows to a client that
            // asked for 5000 looks like the whole answer, and its paging logic never learns
            // otherwise.
            $problems[] = new QueryParameterInvalid(
                'limit',
                $limit,
                $expected,
                \sprintf('limit must be between 1 and %d, got %d.', Criteria::MAXIMUM_LIMIT, $limit),
            );
        }

        return $limit;
    }

    /**
     * A non-negative whole number under one spelling, or null when the client sent none.
     *
     * Shared by `limit` and the price bounds because the three ways a whole number can be
     * misspelled do not vary with what it measures — only the remedy does, which is why the
     * caller supplies both. Written once so a bound and a page size cannot drift into refusing
     * different things.
     *
     * @param array<string, mixed>                $expected what the value had to satisfy,
     *                                                      published as the problem's remedy
     * @param string                              $rule     the same requirement in prose, which
     *                                                      the message reports the value against
     * @param string                              $overflowRule what to say when the value is a
     *                                                              well-spelled number too
     *                                                              large to hold, which
     *                                                              `$rule` describes wrongly
     * @param list<ProvidesApiProblem&\Throwable> $problems
     */
    private function wholeNumber(
        Request $request,
        string $parameter,
        array $expected,
        string $rule,
        string $overflowRule,
        array &$problems,
    ): ?int {
        $raw = $request->query->getString($parameter);

        if ($raw === '') {
            return null;
        }

        // Digits only, so a leading `+`, a decimal point and any stray whitespace are all
        // refused by the same check rather than each needing its own. `ctype_digit` on a
        // non-empty string is exactly "a non-negative whole number" — of the *value*, note,
        // not of its spelling: `0050000` passes too, which is why the canonical form is
        // checked separately below.
        if (!\ctype_digit($raw)) {
            $problems[] = new QueryParameterInvalid(
                $parameter,
                $raw,
                $expected,
                \sprintf('%s, got "%s".', $rule, $raw),
            );

            return null;
        }

        // One spelling per value. `0050000` and `50000` are the same number, and accepting
        // both means the parameter has no canonical form — harmless while nothing keys on it,
        // and a silent source of two cache entries for one question the moment something does.
        //
        // **Before the size check, and the order is load-bearing.** That one measures the
        // string's length, so a zero-padded value is "too large" by its padding rather than by
        // its value: twenty-two zeros were refused as larger than any price this shop can hold,
        // which is an actively misleading thing to tell a client whose number is nought.
        // Canonicalising first means the size check only ever sees a spelling whose length
        // reflects its magnitude.
        if ($raw !== \ltrim($raw, '0') && $raw !== '0') {
            $problems[] = new QueryParameterInvalid(
                $parameter,
                $raw,
                ['pattern' => '^(0|[1-9][0-9]*)$'],
                \sprintf('%s must not carry leading zeros, got "%s".', $parameter, $raw),
            );

            return null;
        }

        // `ctype_digit` is happy with a number no int can hold, and `(int)` then *saturates*
        // rather than overflowing or erroring — so `priceMin=99999999999999999999999` silently
        // became PHP_INT_MAX and answered 200 with an empty page. That is this method's own
        // stated failure, arrived at by a different route: a question answered about a
        // different number than the one asked. Compared as strings, because comparing as ints
        // is exactly the operation that has already lost the information.
        $largest = (string) \PHP_INT_MAX;

        if (\strlen($raw) > \strlen($largest) || (\strlen($raw) === \strlen($largest) && $raw > $largest)) {
            // The caller's remedy, never `PHP_INT_MAX`. What overflowed is this method's own
            // arithmetic — a fact about PHP rather than about the parameter — so publishing it
            // as `expected.maximum` sends a client to retry with a number that fails again:
            // for `limit` because the real ceiling is 100, and for a price bound because
            // 9223372036854775807 does not survive JSON, where a client reading it as a double
            // gets 9223372036854776000 and sends back something larger still.
            //
            // A rule of its own rather than the one above, because overflowing describes a
            // different failure than misspelling and neither wording fits both: a
            // twenty-three-digit price *is* a whole number of minor units, and a page size has
            // nothing to do with what the shop holds.
            $problems[] = new QueryParameterInvalid(
                $parameter,
                $raw,
                $expected,
                \sprintf('%s, got "%s".', $overflowRule, $raw),
            );

            return null;
        }

        return (int) $raw;
    }

    /**
     * The availability states a client asked for, or none if it asked for nothing.
     *
     * **Repeated, not comma-separated:** `?availability[]=in_stock&availability[]=on_backorder`
     * is a union, because that is what ticking two boxes of one facet means everywhere; an
     * equality filter would make it two requests a client has to merge itself.
     *
     * The `[]` spelling is the API's one multi-value convention, and it replaced a comma
     * because a delimiter inside the value cannot be escaped: `%2C` and `,` decode to the
     * same string before any code here runs, so a comma-split parameter can never carry a
     * value containing one. Harmless for a closed enum and unfixable for the free-text
     * parameters this API will grow, so the convention is settled now rather than split per
     * parameter later.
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
        // The wire name carries the brackets; PHP strips them when parsing, so the value
        // arrives under the bare key. Reading `all()` rather than a typed accessor because
        // ParameterBag has none that returns a list — and because the shape has already been
        // checked, so this is a read rather than a second validation.
        $requested = $request->query->all()['availability'] ?? null;

        if ($requested === null) {
            return [];
        }

        // Guaranteed by the shape check that ran before any value was read; stated so the
        // impossible case has a defined outcome rather than a coerced one.
        if (!\is_array($requested)) {
            throw new \LogicException('A multi-value parameter must have been refused as non-array.');
        }

        $allowed = \array_column(Availability::cases(), 'value');

        $states = [];

        foreach ($requested as $state) {
            // A nested array — `?availability[][]=x` — never reaches here: the shape check
            // accepts only a list of scalars under a `[]` name, and refuses everything else
            // before any value is read. Stated as a guard rather than reported, because
            // reporting it here published one mistake once per member: two nested members
            // became two byte-identical problems, which `errors` reserves for genuinely
            // distinct failures.
            if (!\is_string($state)) {
                throw new \LogicException('A nested value must have been refused for its wrong shape.');
            }

            // Trimmed because a client's own join may leave a space and it is not part of the
            // value. Not case-folded: these are enum values, and matching `IN_STOCK` would
            // publish a second spelling nothing else in the API accepts.
            $state = \trim($state);

            // An empty member is a client's join artefact — `?availability[]=` — rather than a
            // state anyone asked for. Skipped rather than reported, because publishing
            // `given.value: ""` tells a client highlighting the offending token to highlight
            // nothing.
            if ($state === '') {
                continue;
            }

            if (Availability::tryFrom($state) === null) {
                $problems[] = new QueryParameterInvalid(
                    'availability[]',
                    $state,
                    ['allowed' => $allowed],
                    \sprintf(
                        'availability must be one of: %s. Repeat the parameter for several.',
                        \implode(', ', $allowed),
                    ),
                );

                continue;
            }

            // Deduplicated, so a repeated state is one accepted value rather than a repeated
            // IN member. Values, not keys, because the filter takes a list.
            if (!\in_array($state, $states, true)) {
                $states[] = $state;
            }
        }

        return $states;
    }
}
