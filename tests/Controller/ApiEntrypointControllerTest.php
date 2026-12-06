<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Controller;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\ContentNegotiationListener;
use Ajajaj\Api\VersionSupport\ApiVersionSupport;
use Ajajaj\Controller\ApiEntrypointController;
use Ajajaj\Tests\ResponseBody;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class ApiEntrypointControllerTest extends TestCase
{
    /**
     * With one version, "every version core knows" and "what every endpoint produces" coincide,
     * so only a narrower answer than core's can show which of the two is published.
     */
    #[Test]
    public function it_publishes_what_every_endpoint_produces_rather_than_every_known_version(): void
    {
        $support = $this->createStub(ApiVersionSupport::class);
        $support->method('commonVersions')->willReturn([]);

        $request = Request::create('/');
        $request->attributes->set(ContentNegotiationListener::NEGOTIATED_VERSION, ApiVersion::default());

        $body = ResponseBody::json(new ApiEntrypointController($support, $this->createStub(HttpKernelInterface::class))($request));

        self::assertSame([], $body['supportedVersions'] ?? null);
    }
}
