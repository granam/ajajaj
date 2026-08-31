<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * That a probe still gets its answer.
 *
 * `/health` is consumed by Docker healthchecks, Kubernetes probes and load balancers, which
 * cannot negotiate a media type and cannot authenticate. It was already exempt from version
 * negotiation (UnversionedRoute); adding a firewall gave it a second way to start failing, and
 * a container that answers 401 to its own healthcheck is restarted in a loop.
 */
final class HealthIsUnauthenticatedTest extends WebTestCase
{
    #[Test]
    public function a_probe_with_no_credential_is_answered(): void
    {
        $client = self::createClient();
        $client->request('GET', '/health');

        self::assertSame(200, $client->getResponse()->getStatusCode());
    }

    /**
     * The assertion that distinguishes `security: false` from `access_control: PUBLIC_ACCESS`,
     * and the reason the firewall is configured the first way. Under PUBLIC_ACCESS the
     * authenticator still runs, so a probe sending a header it cannot parse would be refused
     * — and only this case tells the two configurations apart.
     */
    #[Test]
    public function a_probe_sending_a_malformed_authorization_header_is_still_answered(): void
    {
        $client = self::createClient();
        $client->request('GET', '/health', server: ['HTTP_AUTHORIZATION' => 'this is not a scheme']);

        self::assertSame(200, $client->getResponse()->getStatusCode());
    }

    #[Test]
    public function a_probe_sending_an_unusable_bearer_token_is_still_answered(): void
    {
        $client = self::createClient();
        $client->request('GET', '/health', server: ['HTTP_AUTHORIZATION' => 'Bearer ajajaj_nonsense']);

        self::assertSame(200, $client->getResponse()->getStatusCode());
    }
}
