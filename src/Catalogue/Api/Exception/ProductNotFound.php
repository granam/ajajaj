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
     * Named productCode, not code: Exception already has a non-readonly $code, and a
     * promoted readonly property of that name is a fatal redeclaration.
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
            // No parameter: the code came from the URI path, not a query parameter.
            metadata: new ProblemMetadata(extra: ['productCode' => $this->productCode]),
        );
    }
}
