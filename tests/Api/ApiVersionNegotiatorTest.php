<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Api\ApiFormatNegotiator;
use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\ApiVersionNegotiator;
use Ajajaj\Api\ContentNegotiationListener;
use Ajajaj\Api\Exceptions\ApiVersionNotAvailable;
use Ajajaj\Api\Exceptions\ApiVersionNotSupported;
use Ajajaj\Api\VersionSupport\ApiVersionSupport;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A version core knows but an endpoint cannot produce. With one version every real endpoint
 * produces it, so the refusal is reached here by handing the negotiator an endpoint producing
 * none — which breaks the "always holds the default" contract only for what these tests avoid:
 * a request naming no version.
 */
class ApiVersionNegotiatorTest extends KernelTestCase
{
    private const array SERVEABLE = ['application/json'];

    #[Test]
    public function a_known_version_the_endpoint_cannot_produce_is_refused_as_not_available(): void
    {
        $refusal = self::refusalOf('application/vnd.ajajaj.v1+json', []);

        self::assertInstanceOf(ApiVersionNotAvailable::class, $refusal);
        self::assertSame(
            ['given' => ['header' => 'Accept', 'value' => '1'], 'expected' => ['allowed' => []]],
            self::metadataOf($refusal),
        );
    }

    #[Test]
    public function an_unknown_version_is_still_refused_as_not_supported_with_what_the_endpoint_produces(): void
    {
        $refusal = self::refusalOf('application/vnd.ajajaj.v9+json', [ApiVersion::V1]);

        self::assertInstanceOf(ApiVersionNotSupported::class, $refusal);
        self::assertSame(
            ['given' => ['header' => 'Accept', 'value' => '9'], 'expected' => ['allowed' => [ApiVersion::V1->mediaType()]]],
            self::metadataOf($refusal),
        );
    }

    /** The client's most preferred refusal is the one it can act on, whichever kind it is. */
    #[Test]
    public function the_first_refused_version_decides_which_refusal_is_answered(): void
    {
        self::assertInstanceOf(
            ApiVersionNotSupported::class,
            self::refusalOf('application/vnd.ajajaj.v9+json, application/vnd.ajajaj.v1+json', []),
        );
        self::assertInstanceOf(
            ApiVersionNotAvailable::class,
            self::refusalOf('application/vnd.ajajaj.v1+json, application/vnd.ajajaj.v9+json', []),
        );
    }

    #[Test]
    public function a_version_the_endpoint_produces_is_served(): void
    {
        $request = Request::create('/', server: ['HTTP_ACCEPT' => 'application/vnd.ajajaj.v1+json']);

        self::assertSame(
            ApiVersion::V1->mediaType(),
            new ApiVersionNegotiator()->negotiate($request, self::SERVEABLE, [ApiVersion::V1])->mediaType(),
        );
    }

    /** A seam replacing ApiVersionSupport cannot make the negotiator serve what the route cannot. */
    #[Test]
    public function a_route_unable_to_produce_the_default_is_never_served_it(): void
    {
        foreach (['application/json', '*/*'] as $accept) {
            $request = Request::create('/', server: ['HTTP_ACCEPT' => $accept]);

            try {
                new ApiVersionNegotiator()->negotiate($request, self::SERVEABLE, []);
                self::fail('The default must not be served by a route that cannot produce it: ' . $accept);
            } catch (\LogicException $refusal) {
                self::assertStringContainsString('default API version', $refusal->getMessage(), $accept);
            }
        }
    }

    /** The listener asks by the matched route's name, which is what a declaration is keyed by. */
    #[Test]
    public function the_listener_asks_what_the_matched_route_can_produce(): void
    {
        $support = $this->createMock(ApiVersionSupport::class);
        $support->expects(self::once())->method('versionsFor')->with('api_entrypoint')->willReturn([]);

        $listener = new ContentNegotiationListener(
            new ApiVersionNegotiator(),
            self::getContainer()->get(ApiFormatNegotiator::class),
            $support,
            $this->createStub(ResourceMetadataCollectionFactoryInterface::class),
            ['json' => ['application/json']],
        );

        $request = Request::create('/', server: ['HTTP_ACCEPT' => 'application/vnd.ajajaj.v1+json']);
        $request->attributes->set('_route', 'api_entrypoint');

        $this->expectException(ApiVersionNotAvailable::class);

        $listener(new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        ));
    }

    /**
     * @param list<ApiVersion> $producible
     */
    private static function refusalOf(string $accept, array $producible): \Throwable
    {
        $request = Request::create('/', server: ['HTTP_ACCEPT' => $accept]);

        try {
            new ApiVersionNegotiator()->negotiate($request, self::SERVEABLE, $producible);
        } catch (ApiVersionNotAvailable | ApiVersionNotSupported $refusal) {
            return $refusal;
        }

        self::fail('A version the endpoint cannot produce must be refused.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function metadataOf(ApiVersionNotAvailable|ApiVersionNotSupported $refusal): array
    {
        $metadata = $refusal->apiProblem()->metadata;
        self::assertNotNull($metadata);

        return ['given' => $metadata->given, 'expected' => $metadata->expected];
    }
}
