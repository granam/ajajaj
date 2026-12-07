<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Api;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\SecurityScheme as SecuritySchemeModel;
use ApiPlatform\OpenApi\OpenApi;
use ArrayObject;

/**
 * A decorator because a security scheme belongs to the document. API Platform's own
 * `swagger.http_auth` would also make it a global requirement, marking the public catalogue
 * as needing a credential; each operation that needs one names it instead.
 */
readonly class AccessTokenSecuritySchemeOpenApiFactory implements OpenApiFactoryInterface
{
    public const string NAME = 'jwt';

    public function __construct(
        private OpenApiFactoryInterface $decorated,
    ) {}

    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);
        $components = $openApi->getComponents();

        $schemes = $components->getSecuritySchemes() ?? new ArrayObject();
        $schemes[self::NAME] = new SecuritySchemeModel(
            type: 'http',
            description: <<<'MARKDOWN'
                A **JWT** access token (RFC 7519) from `POST /auth/token`, sent as
                `Authorization: Bearer <accessToken>`.

                Treat it as opaque: its claims are not part of this API's contract, and
                `expiresIn` says how long it lasts.
                MARKDOWN,
            scheme: 'bearer',
            bearerFormat: 'JWT',
        );

        return $openApi->withComponents($components->withSecuritySchemes($schemes));
    }
}
