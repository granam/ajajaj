<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Api;

use Ajajaj\Api\RateLimit\RateLimited;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OperationModel;
use ApiPlatform\OpenApi\Model\RequestBody as RequestBodyModel;
use ApiPlatform\OpenApi\Model\Response as ResponseModel;

/**
 * What a client receives for its e-mail and password, or for a refresh token.
 *
 * Two API Platform operations rather than a plain controller, so they are documented,
 * negotiated and error-rendered exactly like every other endpoint.
 */
#[ApiResource(
    shortName: 'AccessToken',
    operations: [
        new Post(
            uriTemplate: '/auth/token',
            name: self::CREATE_OPERATION,
            status: 200,
            // Anonymous, so the per-account write limit has nothing to count; a login limit keyed
            // on the client and the e-mail is still missing (docs/implementation/rate-limit.md).
            extraProperties: [RateLimited::KEY => false],
            // RFC 6749 §5.1: a response carrying a credential must never be stored by a cache.
            headers: ['Cache-Control' => 'no-store'],
            // Read by the processor, as the product writes are: API Platform's deserializer and
            // validator would each answer a bad body in a shape other than RFC 9457.
            deserialize: false,
            validate: false,
            openapi: new OperationModel(
                summary: 'Log in: exchange an e-mail and password for an access token.',
                description: <<<'MARKDOWN'
                    The **`accessToken`** is a JWT. Send it as `Authorization: Bearer <accessToken>`
                    on every request that needs a credential; here, paste it into **Authorize**.
                    It is short-lived: `expiresIn` says for how many seconds, and a request after
                    that answers `401` `authentication-required`.

                    Before then, exchange the **`refreshToken`** at `POST /auth/token/refresh`
                    for a new pair. A refresh token works once; keep the one each refresh
                    returns and discard the old.

                    The token says only who you are. What you may do is read from your roles on
                    every request, so a role taken away, or a deactivated account, stops working
                    at once rather than when the token expires.

                    A wrong e-mail, a wrong password and a deactivated account all answer the
                    same `401` `credentials-rejected`, and nothing you send is repeated in an
                    error.
                    MARKDOWN,
                requestBody: new RequestBodyModel(
                    description: 'The account to log in as.',
                    content: new \ArrayObject([
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['email', 'password'],
                                'properties' => [
                                    'email' => ['type' => 'string', 'format' => 'email'],
                                    'password' => ['type' => 'string', 'format' => 'password'],
                                ],
                            ],
                            'example' => ['email' => 'admin@example.com', 'password' => 'correct horse battery staple'],
                        ],
                    ]),
                    required: true,
                ),
                responses: [
                    '200' => new ResponseModel(description: 'An access token and the refresh token that renews it.'),
                    '400' => new ResponseModel(description: 'The body was empty, was not JSON, or was JSON that is not an object.'),
                    '401' => new ResponseModel(description: 'The e-mail and password do not match an active account.'),
                    '415' => new ResponseModel(description: 'The body was sent under a `Content-Type` this endpoint does not read.'),
                    '422' => new ResponseModel(
                        description: 'A member is missing, is not a string, or is unknown. One problem per '
                            . 'member, addressed by `given.pointer`.',
                    ),
                ],
            ),
            processor: 'ajajaj.identity.access_token_processor',
        ),
        new Post(
            uriTemplate: '/auth/token/refresh',
            name: self::REFRESH_OPERATION,
            status: 200,
            extraProperties: [RateLimited::KEY => false],
            headers: ['Cache-Control' => 'no-store'],
            deserialize: false,
            validate: false,
            openapi: new OperationModel(
                summary: 'Exchange a refresh token for a new access token and a new refresh token.',
                description: <<<'MARKDOWN'
                    The refresh token sent is spent by this request; the one in the response
                    replaces it. **Sending a spent refresh token again revokes every refresh
                    token descended from the same login**, because a token used twice has been
                    copied and the server cannot tell the copy from the original. Log in again
                    with the password after that. Access tokens already issued keep working
                    until they expire.

                    So a client that retries a refresh after a lost response will be logged
                    out. Retry with the password, not with the same refresh token.

                    No `Authorization` header is needed, and one that is sent is ignored: the
                    access token is usually the expired thing this request replaces.
                    MARKDOWN,
                requestBody: new RequestBodyModel(
                    description: 'The refresh token from the last login or refresh.',
                    content: new \ArrayObject([
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['refreshToken'],
                                'properties' => [
                                    'refreshToken' => ['type' => 'string'],
                                ],
                            ],
                            'example' => ['refreshToken' => 'ajajaj_4f9c…'],
                        ],
                    ]),
                    required: true,
                ),
                responses: [
                    '200' => new ResponseModel(description: 'A new access token and the refresh token that replaces the one sent.'),
                    '400' => new ResponseModel(description: 'The body was empty, was not JSON, or was JSON that is not an object.'),
                    '401' => new ResponseModel(
                        description: 'The refresh token is unknown, expired or already used, or its account '
                            . 'is deactivated.',
                    ),
                    '415' => new ResponseModel(description: 'The body was sent under a `Content-Type` this endpoint does not read.'),
                    '422' => new ResponseModel(
                        description: 'A member is missing, is not a string, or is unknown. One problem per '
                            . 'member, addressed by `given.pointer`.',
                    ),
                ],
            ),
            processor: 'ajajaj.identity.access_token_processor',
        ),
    ],
)]
readonly class AccessTokenResource
{
    public const string CREATE_OPERATION = '_api_/auth/token_post';
    public const string REFRESH_OPERATION = '_api_/auth/token/refresh_post';

    public function __construct(
        #[ApiProperty(openapiContext: [
            'description' => 'A JWT (RFC 7519), sent as `Authorization: Bearer '
                . '<accessToken>`. Treat it as opaque: its claims are not part of the contract.',
        ])]
        public string $accessToken,
        /** Always `Bearer`: the scheme to send the access token under. */
        public string $tokenType,
        /** Seconds until the access token stops working. */
        public int $expiresIn,
        #[ApiProperty(openapiContext: [
            'description' => 'An opaque string, not a JWT. Send it to `POST /auth/token/refresh`; '
                . 'it works once.',
        ])]
        public string $refreshToken,
        /** Seconds until the refresh token stops working, if it is not used before. */
        public int $refreshTokenExpiresIn,
    ) {}
}
