<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\MediaType as MediaTypeModel;
use ApiPlatform\OpenApi\OpenApi;
use ArrayObject;

/**
 * Publishes the Problem schema and points every error response at it.
 *
 * A global decorator rather than per-operation annotation, which is the exception CLAUDE.md
 * allows — but here it is not merely allowed, it is the only option: attribute arguments
 * must be constant expressions, so a helper call cannot appear inside #[ApiResource] at all
 * ("Constant expression contains invalid operations").
 *
 * That constraint turns out to be the better design. Attaching the schema centrally means a
 * future endpoint documents its errors correctly without its author remembering to, and
 * API Platform's stock `Error` schema — which does not match what this API publishes —
 * cannot creep back in one operation at a time.
 */
final readonly class ProblemSchemaOpenApiFactory implements OpenApiFactoryInterface
{
    public function __construct(
        private OpenApiFactoryInterface $decorated,
    ) {
    }

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);

        $schemas = $openApi->getComponents()->getSchemas() ?? new ArrayObject();
        $schemas[ProblemSchema::NAME] = new ArrayObject(ProblemSchema::definition());

        $openApi = $openApi->withComponents($openApi->getComponents()->withSchemas($schemas));

        foreach ($openApi->getPaths()->getPaths() as $path => $pathItem) {
            $operation = $pathItem->getGet();

            if ($operation === null) {
                continue;
            }

            $openApi->getPaths()->addPath(
                $path,
                $pathItem->withGet($operation->withResponses(
                    $this->withProblemSchema($operation->getResponses()),
                )),
            );
        }

        return $openApi;
    }

    /**
     * @param array<int|string, mixed> $responses
     *
     * @return array<int|string, mixed>
     */
    private function withProblemSchema(array $responses): array
    {
        $mediaType = new MediaTypeModel(new ArrayObject(['$ref' => ProblemSchema::REF]));

        foreach ($responses as $status => $response) {
            if ((int) $status < 400) {
                continue;
            }

            // Both media types: RFC 9457 asks for application/problem+json, which is what
            // we send, but a client generated for application/json would otherwise find no
            // schema for the response it actually receives.
            $responses[$status] = $response->withContent(new ArrayObject([
                'application/problem+json' => $mediaType,
                'application/json' => $mediaType,
            ]));
        }

        return $responses;
    }
}
