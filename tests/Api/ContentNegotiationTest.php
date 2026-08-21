<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\ResponseBody;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * One unsupported version, one error — on every route.
 *
 * The failure this exists to prevent was silent to a client branching on `status`: both
 * routes answered 406, but only the entrypoint published `unsupported-api-version` with the
 * supported media types in `metadata`. The catalogue routes are API Platform operations,
 * whose own content negotiation ran first and threw a bare `NotAcceptableHttpException`, so
 * the richer error was reachable on exactly the route a client is least likely to call.
 */
final class ContentNegotiationTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Locale('cs', default: true));

        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Popis.');
        $entityManager->persist($product);
        $entityManager->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function problemFor(string $uri, string $accept): array
    {
        $this->client->request('GET', $uri, server: ['HTTP_ACCEPT' => $accept]);

        return ResponseBody::json($this->client->getResponse());
    }

    /**
     * A decoded body is `array<string, mixed>` by construction, so every step into `metadata`
     * is an access on mixed. Narrowing once here rather than at each assertion keeps those
     * out of the PHPStan baseline, which this project ratchets down rather than up.
     *
     * The assertion is not ceremony: `metadata` is published for every problem — `{}` when
     * there is nothing to report — so a body without it is a contract violation and this is
     * where it should be caught.
     *
     * @return array<string, mixed>
     */
    private function metadataOf(string $uri, string $accept): array
    {
        $metadata = $this->problemFor($uri, $accept)['metadata'] ?? null;

        self::assertIsArray($metadata, $uri);

        /** @var array<string, mixed> $metadata */
        return $metadata;
    }

    /**
     * @return array<string, mixed>
     */
    private function givenOf(string $uri, string $accept): array
    {
        $given = $this->metadataOf($uri, $accept)['given'] ?? null;

        self::assertIsArray($given, $uri);

        /** @var array<string, mixed> $given */
        return $given;
    }

    /**
     * @return array<string, mixed>
     */
    private function expectedOf(string $uri, string $accept): array
    {
        $expected = $this->metadataOf($uri, $accept)['expected'] ?? null;

        self::assertIsArray($expected, $uri);

        /** @var array<string, mixed> $expected */
        return $expected;
    }

    /**
     * The `Done when` of the issue this closes: the same request, refused the same way,
     * whichever route it reaches.
     */
    #[Test]
    public function every_route_refuses_an_unsupported_version_with_the_same_type(): void
    {
        foreach (['/', '/products', '/products/1560'] as $uri) {
            $problem = $this->problemFor($uri, 'application/vnd.ajajaj.v9+json');

            self::assertSame('/errors/unsupported-api-version', $problem['type'], $uri);
            self::assertSame(406, $problem['status'], $uri);
        }
    }

    /**
     * Not only in `detail`, which RFC 9457 defines as prose a client must not parse. The
     * generic 406 put the supported types there and nowhere else, so a client could not
     * discover which versions exist without string-matching a message free to be reworded.
     */
    #[Test]
    public function every_route_names_the_header_at_fault_and_lists_what_it_supports(): void
    {
        $supported = \array_map(
            static fn(ApiVersion $version): string => $version->mediaType(),
            ApiVersion::cases(),
        );

        foreach (['/', '/products', '/products/1560'] as $uri) {
            $given = $this->givenOf($uri, 'application/vnd.ajajaj.v9+json');

            self::assertSame('Accept', $given['header'], $uri);
            self::assertSame('9', $given['value'], $uri);
            self::assertSame(
                $supported,
                $this->expectedOf($uri, 'application/vnd.ajajaj.v9+json')['supported'],
                $uri,
            );
        }
    }

    /**
     * An unsupported *format* is a different problem from an unsupported *version*, and
     * collapsing them would tell a client asking for CSV that it named a version that does
     * not exist. The version error must not swallow the format error.
     */
    #[Test]
    public function an_unsupported_format_stays_distinguishable_from_an_unsupported_version(): void
    {
        foreach (['/', '/products', '/products/1560'] as $uri) {
            $problem = $this->problemFor($uri, 'text/csv');

            self::assertNotSame('/errors/unsupported-api-version', $problem['type'], $uri);
            self::assertSame(406, $problem['status'], $uri);
        }
    }

    /**
     * The same drift, from the other side. The entrypoint negotiated no format at all, so a
     * client asking for CSV was answered 200 with a JSON body — while the catalogue routes
     * refused it. A format this API cannot produce is now one error everywhere, and it names
     * the header and the types it can serve in `metadata` rather than only in prose.
     */
    #[Test]
    public function every_route_refuses_an_unsupported_format_the_same_way(): void
    {
        foreach (['/', '/products', '/products/1560'] as $uri) {
            $problem = $this->problemFor($uri, 'text/csv');

            self::assertSame('/errors/unsupported-api-format', $problem['type'], $uri);
            self::assertSame(406, $problem['status'], $uri);

            $given = $this->givenOf($uri, 'text/csv');
            self::assertSame('Accept', $given['header'], $uri);
            self::assertSame('text/csv', $given['value'], $uri);

            $supported = $this->expectedOf($uri, 'text/csv')['supported'] ?? null;
            self::assertIsArray($supported, $uri);
            self::assertContains(ApiVersion::default()->mediaType(), $supported, $uri);
        }
    }

    /**
     * A version we do not have is reported as a version problem, never as a format one — even
     * though the media type carrying it is, strictly, also unserializable. Format negotiation
     * running first would answer truthfully and uselessly: the fix is to name a version that
     * exists, which a list of media types does not say.
     */
    #[Test]
    public function a_bad_version_outranks_the_format_it_is_carried_in(): void
    {
        foreach (['/', '/products', '/products/1560'] as $uri) {
            self::assertSame(
                '/errors/unsupported-api-version',
                $this->problemFor($uri, 'application/vnd.ajajaj.v9+json')['type'],
                $uri,
            );
        }
    }

    /**
     * PhpStorm's HTTP client sends `*\/*; charset=utf-8`, and willdurand/negotiation reads a
     * media-range parameter as a match constraint — so a wildcard carrying an informational
     * one matches nothing. Without the retry, the tooling most likely to explore the API is
     * the tooling most likely to be refused by it.
     */
    #[Test]
    public function a_wildcard_carrying_parameters_is_still_a_wildcard(): void
    {
        foreach (['/', '/products', '/products/1560'] as $uri) {
            $this->client->request('GET', $uri, server: ['HTTP_ACCEPT' => '*/*; charset=utf-8']);

            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $uri);
        }
    }

    /**
     * The listener runs below RouterListener, so a request that never resolves to a route is
     * refused as one that does not exist rather than one we could not have represented. A
     * client that got the path wrong should be told that, not sent chasing its Accept header.
     */
    #[Test]
    public function a_request_to_no_route_is_not_reported_as_a_negotiation_failure(): void
    {
        foreach ([
            'application/vnd.ajajaj.v9+json',
            'text/csv',
        ] as $accept) {
            $problem = $this->problemFor('/no-such-route', $accept);

            self::assertSame(404, $problem['status'], $accept);
        }
    }

    /**
     * Same ordering, one step later: a method this route does not serve outranks anything the
     * Accept header asked for.
     */
    #[Test]
    public function a_method_the_route_does_not_serve_outranks_the_accept_header(): void
    {
        $this->client->request('POST', '/products', server: [
            'HTTP_ACCEPT' => 'application/vnd.ajajaj.v9+json',
        ]);

        self::assertSame(405, $this->client->getResponse()->getStatusCode());
    }

    /**
     * A client with no opinion gets the default rather than an error — the whole reason the
     * negotiator distinguishes "asked for a version we do not have" from "did not ask".
     */
    #[Test]
    public function a_client_expressing_no_version_preference_is_served_the_default(): void
    {
        foreach (['application/json', '*/*', ApiVersion::default()->mediaType()] as $accept) {
            foreach (['/', '/products', '/products/1560'] as $uri) {
                $this->client->request('GET', $uri, server: ['HTTP_ACCEPT' => $accept]);

                self::assertSame(
                    200,
                    $this->client->getResponse()->getStatusCode(),
                    \sprintf('%s with Accept: %s', $uri, $accept),
                );
            }
        }
    }
}
