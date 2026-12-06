<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameterRegistry;
use Ajajaj\Catalogue\Api\Exceptions\ProductNotFound;
use Ajajaj\Catalogue\Api\Exceptions\QueryParameterUnknown;
use Ajajaj\Catalogue\Api\QueryParameter\ParameterShapes;
use Ajajaj\Catalogue\Api\QueryParameter\ParsingLosses;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Translation\RequestedLocale;
use ApiPlatform\Metadata\Operation as OperationMetadata;
use ApiPlatform\State\ProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Publishes one stored product, looked up by its merchant code.
 *
 * The seam where API Platform meets this core's own services, and only that: it negotiates
 * the locale and currency out of the HTTP request and hands them to ProductPresenter, which
 * knows no request exists. Assembling the DTO is deliberately not done here — the list
 * endpoint assembles the same one, and two construction sites is how a field added to
 * ProductResource reaches one endpoint and not the other.
 *
 * @implements ProviderInterface<ProductResource>
 */
readonly class ProductProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ProductPresenter $presenter,
        private RequestStack $requestStack,
        private QueryParameterRegistry $queryParameters,
        private ParameterShapes $parameterShapes,
        private ParsingLosses $parsingLosses,
        private RequestedLocale $requestedLocale,
        private string $defaultCurrency,
    ) {}

    /**
     * Never null, though the interface permits it: a product that is not found is a
     * problem this endpoint reports, not an empty answer it returns.
     */
    public function provide(OperationMetadata $operation, array $uriVariables = [], array $context = []): ProductResource
    {
        // Before the lookup: a request naming a parameter this endpoint does not accept, or
        // spelling an accepted one as an array, is malformed whether or not the product
        // exists — and answering 404 first would tell a client its typo was a missing
        // product.
        $this->refuseMalformedParameters();

        $code = $uriVariables['code'] ?? null;
        $code = \is_scalar($code) ? (string) $code : '';

        $product = $this->entityManager
            ->getRepository(Product::class)
            ->findOneBy(['code' => $code]);

        if ($product === null) {
            throw new ProductNotFound($code);
        }

        return $this->presenter->present(
            $product,
            $this->requestedLocale->of($this->requestStack->getCurrentRequest()),
            $this->requestedCurrency(),
        );
    }

    private function requestedCurrency(): string
    {
        return $this->requestStack->getCurrentRequest()?->query->getString('currency')
            ?: $this->defaultCurrency;
    }

    /**
     * Refuses a parameter this endpoint does not accept, or one whose value arrived in the
     * wrong shape, rather than ignoring either.
     *
     * The accepted set is the union of what every module declared for this operation, so a
     * plugin adding one does not edit this class — and a name nobody declared is still
     * refused, which is the property that made refusing unknown names worth doing.
     *
     * Only the first mistake is reported — unlike the collection endpoint, which collects,
     * because that one validates values too and a client fixing them one round trip at a
     * time is the cost this avoids. This endpoint reads no value beyond the parameter names
     * themselves, so the round trips a client can be sent on are bounded by how many
     * parameters it sent rather than by how many rules each one broke.
     *
     * The shape is checked here rather than where `currency` is read, because reading it is
     * already too late: `getString()` throws on a non-scalar value, so the request would end
     * in the framework's vocabulary carrying no accepted set.
     */
    private function refuseMalformedParameters(): void
    {
        $request = $this->requestStack->getCurrentRequest();

        if ($request === null) {
            return;
        }

        foreach ($request->query->all() as $parameter => $value) {
            // `declaresInEitherShape()`, not `accepts()`: a name whose other spelling this
            // operation takes is a known parameter in the wrong shape, which the shape check
            // below reports with the spelling to use rather than sending the client hunting
            // for another name.
            if ($this->queryParameters->declaresInEitherShape(OperationName::Product, (string) $parameter)) {
                continue;
            }

            // Spelled as the client wrote it, through the same rule the shape check uses, so
            // the name it sees refused is the one it sent — the accepted set beside it is
            // published in wire spellings.
            throw new QueryParameterUnknown(
                $this->parameterShapes->spellingOf($parameter, $value),
                $this->queryParameters->acceptedNames(OperationName::Product),
            );
        }

        $wrongShapeProblems = $this->parameterShapes->refuseValuesOfWrongShape(
            $request->query->all(),
            OperationName::Product,
        );

        if ($wrongShapeProblems !== []) {
            throw $wrongShapeProblems[0];
        }

        $lostInputProblems = $this->parsingLosses->refuseInputLostInParsing($request, OperationName::Product);

        if ($lostInputProblems !== []) {
            throw $lostInputProblems[0];
        }
    }
}
