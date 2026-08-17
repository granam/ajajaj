<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Exception;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ProductNotFound extends NotFoundHttpException implements ProvidesApiProblem
{
    /**
     * The property is named productCode, not code: Exception already has a non-readonly
     * $code, and a promoted readonly property of that name is a fatal redeclaration. The
     * published member has no such constraint and is `product.code`.
     */
    public function __construct(
        private readonly string $productCode,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(\sprintf('No product with code "%s".', $productCode), $previous);
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'product-not-found',
            title: 'Product not found',
            status: 404,
            // No `given`: the code came from the URI path, and it identifies what was looked
            // for rather than being a value that failed a rule. Nested under `product` so the
            // member reads as that entity's code — `metadata.product.code` — instead of a
            // flat `productCode` prefixing its way to the same meaning.
            metadata: new ProblemMetadata(extra: ['product' => ['code' => $this->productCode]]),
        );
    }
}
