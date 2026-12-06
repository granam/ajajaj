<?php

declare(strict_types=1);

namespace Ajajaj\Api\QueryParameter;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Parameter as ParameterModel;
use ApiPlatform\OpenApi\OpenApi;

/**
 * Publishes every declared query parameter into the operation that accepts it.
 *
 * A decorator rather than the `parameters:` argument of #[ApiResource], and not by
 * preference: attribute arguments must be constant expressions, so a set collected from
 * tagged services cannot be written there at all ("Constant expression contains invalid
 * operations" — the same constraint that made ProblemSchemaOpenApiFactory a decorator, and
 * that makes ProblemSchema::REF a longhand string).
 *
 * The constraint gives the property the issue asked for. A module outside the catalogue can
 * add a parameter that appears in `/openapi` without editing this file or ProductResource — and
 * because the same registry answers the provider, a name cannot be accepted without being
 * documented, or documented without being accepted. Those were previously two lists that
 * agreed by hand.
 *
 * Declared parameters are appended to whatever the operation already documents, so a
 * hand-written `Accept-Language` header — a header, not a query parameter, and outside this
 * mechanism — is preserved rather than replaced.
 */
readonly class DeclaredQueryParameterOpenApiFactory implements OpenApiFactoryInterface
{
    public function __construct(
        private OpenApiFactoryInterface $decorated,
        private QueryParameterRegistry $registry,
    ) {}

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);
        $paths = $openApi->getPaths();

        foreach ($paths->getPaths() as $path => $pathItem) {
            $operationName = OperationName::tryFrom($path);
            $operation = $pathItem->getGet();

            // A path this mechanism does not describe — API Platform's own documentation
            // and context routes — is left exactly as it was, rather than being given an
            // empty parameter list.
            if ($operationName === null || $operation === null) {
                continue;
            }

            $declared = $this->registry->forOperation($operationName);

            if ($declared === []) {
                continue;
            }

            $paths->addPath($path, $pathItem->withGet($operation->withParameters([
                ...$operation->getParameters(),
                ...\array_map(self::publish(...), $declared),
            ])));
        }

        return $openApi;
    }

    private static function publish(QueryParameter $parameter): ParameterModel
    {
        return new ParameterModel(
            name: $parameter->wireName(),
            in: 'query',
            description: $parameter->description,
            required: false,
            schema: $parameter->wireSchema(),
        );
    }
}
