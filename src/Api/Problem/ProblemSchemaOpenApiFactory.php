<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\MediaType as MediaTypeModel;
use ApiPlatform\OpenApi\Model\Operation as OperationModel;
use ApiPlatform\OpenApi\Model\PathItem as PathItemModel;
use ApiPlatform\OpenApi\Model\Response as ResponseModel;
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
readonly class ProblemSchemaOpenApiFactory implements OpenApiFactoryInterface
{
    /**
     * @param iterable<DocumentsProblemType> $problemTypeDocumentation
     */
    public function __construct(
        private OpenApiFactoryInterface $decorated,
        private ProblemTypeRegistry $problemTypes,
        private iterable $problemTypeDocumentation = [],
    ) {}

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);

        $schemas = $openApi->getComponents()->getSchemas() ?? new ArrayObject();
        $schemas[ProblemSchema::NAME] = new ArrayObject(ProblemSchema::definition());

        $publishedBy = [];

        foreach ($this->problemTypeDocumentation as $documentation) {
            $slug = $this->ownTypeOf($documentation->documentedException())->slug;
            $componentName = self::componentNameFor($slug);

            if (isset($publishedBy[$componentName])) {
                throw new Exceptions\ProblemSchemaPublishedTwice(
                    $componentName,
                    $documentation::class,
                    $publishedBy[$componentName],
                );
            }

            $publishedBy[$componentName] = $documentation::class;
            $schemas[$componentName] = new ArrayObject(
                self::specificDefinition($documentation, $slug),
            );
        }

        $openApi = $openApi->withComponents($openApi->getComponents()->withSchemas($schemas));

        foreach ($openApi->getPaths()->getPaths() as $path => $pathItem) {
            $openApi->getPaths()->addPath($path, $this->withProblemResponses($pathItem));
        }

        return $openApi;
    }

    /**
     * Its own entry, not a parent's: under an inherited type, this schema would be published as
     * the parent's.
     *
     * @param class-string<ProvidesApiProblem> $exception
     */
    private function ownTypeOf(string $exception): ProblemType
    {
        return $this->problemTypes->all()[$exception]
            ?? throw new Exceptions\ProblemTypeNotDeclared($exception);
    }

    /**
     * Every method of one path, not only GET.
     *
     * GET-only was harmless for as long as the API was read-only, and stopped being so the
     * moment a write existed: API Platform documents a write operation's errors with its own
     * `Error` and `ConstraintViolation` schemas, neither of which this API ever returns. So
     * `POST /products` published a 422 shaped like a ConstraintViolationList while returning
     * an RFC 9457 problem — and documentation that is wrong is worse than documentation that
     * is missing, because a generated client trusts it.
     *
     * Spelled out per verb rather than driven by a name-built method call: PathItem's
     * accessors are what they are, and a dynamic `{'with' . $method}()` would hide a typo
     * from static analysis until the documentation was silently missing a method again.
     */
    private function withProblemResponses(PathItemModel $pathItem): PathItemModel
    {
        $get = $pathItem->getGet();

        if ($get !== null) {
            $pathItem = $pathItem->withGet($this->documenting($get));
        }

        $post = $pathItem->getPost();

        if ($post !== null) {
            $pathItem = $pathItem->withPost($this->documenting($post));
        }

        $patch = $pathItem->getPatch();

        if ($patch !== null) {
            $pathItem = $pathItem->withPatch($this->documenting($patch));
        }

        $put = $pathItem->getPut();

        if ($put !== null) {
            $pathItem = $pathItem->withPut($this->documenting($put));
        }

        $delete = $pathItem->getDelete();

        if ($delete !== null) {
            $pathItem = $pathItem->withDelete($this->documenting($delete));
        }

        return $pathItem;
    }

    /**
     * An operation whose error responses point at the Problem schema.
     *
     * `getResponses()` is nullable, and an operation that declares none has nothing to
     * repoint — so the null becomes an empty list here rather than at five call sites.
     */
    private function documenting(OperationModel $operation): OperationModel
    {
        return $operation->withResponses($this->withProblemSchema($operation->getResponses() ?? []));
    }

    /**
     * `product-not-found` becomes `ProblemProductNotFound`, so the components list groups the
     * problem schemas together and a reader who has branched on a type can find its schema by
     * name without a lookup table.
     */
    private static function componentNameFor(string $typeSlug): string
    {
        return ProblemSchema::NAME . \str_replace(' ', '', \ucwords(\str_replace('-', ' ', $typeSlug)));
    }

    /**
     * One problem type, as the base schema plus what only it publishes.
     *
     * `allOf` rather than a copy: the envelope is defined once, so a change to the standard
     * members reaches every type's schema. The second member narrows `metadata` alone —
     * `given` and `expected` still come from the base, and stay open, because a type may
     * publish either alongside its own data.
     *
     * The ArrayObject around the properties is what keeps them a JSON *object*. A type whose
     * metadata is entirely core vocabulary declares none of its own, and an empty PHP array
     * encodes as `[]` — which OpenAPI rejects, since `properties` must be a map. It looks
     * like a cosmetic difference right up to the point a generator or validator reads it.
     *
     * @return array<string, mixed>
     */
    private static function specificDefinition(DocumentsProblemType $documentation, string $slug): array
    {
        return [
            'allOf' => [
                ['$ref' => ProblemSchema::REF],
                [
                    'type' => 'object',
                    'properties' => [
                        'metadata' => [
                            'type' => 'object',
                            'additionalProperties' => true,
                            'properties' => new ArrayObject($documentation->metadataProperties()),
                        ],
                    ],
                ],
            ],
            'description' => \sprintf(
                '%s Published with `type` "/errors/%s".',
                $documentation->description(),
                $slug,
            ),
        ];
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

            // API Platform builds these itself and puts a Response model in every slot.
            // Asserted rather than skipped: an entry that is not one means the upstream
            // shape changed, and silently leaving that response undocumented is precisely
            // the failure this factory exists to prevent.
            \assert($response instanceof ResponseModel);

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
