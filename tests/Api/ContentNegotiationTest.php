<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\VersionSupport\ApiVersionSupport;
use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\Identity\AuthenticatedClient;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * One unsupported version, one error — on every route.
 *
 * The failure this exists to prevent was silent to a client branching on `status`: both
 * routes answered 406, but only the entrypoint named the version problem, with the supported
 * media types in `metadata`. The catalogue routes are API Platform operations,
 * whose own content negotiation ran first and threw a bare `NotAcceptableHttpException`, so
 * the richer error was reachable on exactly the route a client is least likely to call.
 */
class ContentNegotiationTest extends WorkerModeWebTestCase
{
    private KernelBrowser $client;

    /**
     * The write endpoints require a permission, so the negotiation tests that exercise them
     * carry a credential holding it.
     *
     * The trap is that removing it does not simply fail them. **Version** refusals answer 406
     * either way, because this listener runs at 30 and `PermissionListener` at 6 — so those
     * assertions hold while testing the auth refusal instead of the one they name. **Format**
     * refusals on an API Platform route are the other way round: this listener defers them, so
     * they are raised inside the controller and relabelled on `kernel.exception`, which is
     * after authorization — an unauthenticated one answers 401 and fails loudly.
     *
     * Both halves are why the credential is here: one class of test would lie and the other
     * would break, and neither would be about negotiation any more.
     *
     * @var array<string, string>
     */
    private array $credential;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->credential = AuthenticatedClient::writingProducts($this->client);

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

            self::assertSame('/errors/api-version-not-supported', $problem['type'], $uri);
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
                $this->expectedOf($uri, 'application/vnd.ajajaj.v9+json')['allowed'],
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

            self::assertNotSame('/errors/api-version-not-supported', $problem['type'], $uri);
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

            self::assertSame('/errors/api-format-not-supported', $problem['type'], $uri);
            self::assertSame(406, $problem['status'], $uri);

            $given = $this->givenOf($uri, 'text/csv');
            self::assertSame('Accept', $given['header'], $uri);
            self::assertSame('text/csv', $given['value'], $uri);

            $supported = $this->expectedOf($uri, 'text/csv')['allowed'] ?? null;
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
                '/errors/api-version-not-supported',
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
        // DELETE, because the catalogue deliberately offers none: removing a product that
        // appears in past orders is the wrong meaning of "delete", and what a merchant wants
        // is a visibility flag that does not exist yet (docs/write-api.md). POST used to
        // serve here and now creates products, which is why this names a verb the API has
        // decided against rather than one it has merely not built.
        $this->client->request('DELETE', '/products/1560', server: [
            'HTTP_ACCEPT' => 'application/vnd.ajajaj.v9+json',
        ]);

        self::assertSame(405, $this->client->getResponse()->getStatusCode());
    }

    /**
     * Both types must be findable in the documentation, or a client cannot learn that the two
     * 406s exist, let alone which one tells it to change the version and which the media type.
     * Neither was published before: the version problem had no DocumentsProblemType at all,
     * and the format problem did not exist.
     *
     * `properties` is asserted to be an *object* because an empty PHP array encodes as `[]`,
     * which OpenAPI rejects — `properties` must be a map. Both of these declare no metadata of
     * their own, so they are exactly the case that gets it wrong, and the mistake is invisible
     * until a generator or validator reads the spec.
     */
    #[Test]
    public function both_negotiation_failures_are_published_as_their_own_problem_types(): void
    {
        $this->client->request('GET', '/openapi.json', server: ['HTTP_ACCEPT' => 'application/json']);
        $schemas = ResponseBody::json($this->client->getResponse())['components'] ?? null;

        self::assertIsArray($schemas);
        $schemas = $schemas['schemas'] ?? null;
        self::assertIsArray($schemas);

        foreach (['ProblemApiVersionNotSupported', 'ProblemApiFormatNotSupported'] as $component) {
            self::assertArrayHasKey($component, $schemas, $component);

            $allOf = $schemas[$component]['allOf'] ?? null;
            self::assertIsArray($allOf, $component);
            self::assertSame(['$ref' => '#/components/schemas/Problem'], $allOf[0], $component);

            $own = $allOf[1] ?? null;
            self::assertIsArray($own, $component);

            $ownProperties = $own['properties'] ?? null;
            self::assertIsArray($ownProperties, $component);

            $metadata = $ownProperties['metadata'] ?? null;
            self::assertIsArray($metadata, $component);

            self::assertSame([], $metadata['properties'], $component);
        }

        self::assertStringContainsString(
            '"properties":{}',
            ResponseBody::of($this->client->getResponse()),
            'an empty properties map must encode as an object, not as []',
        );
    }

    /**
     * The routes a listener over *every* route most easily breaks, and the ones a green suite
     * covering only the catalogue would never notice. Each is listed with the `Accept` a real
     * client sends, because the header these tests originally omitted is exactly the case that
     * passes: negotiation only fails once something is actually asked for.
     */
    #[Test]
    public function the_infrastructure_routes_still_serve_what_they_exist_to_serve(): void
    {
        foreach ([
            // Probes send whatever their tooling defaults to and cannot negotiate.
            ['/health', 'text/csv'],
            ['/health', 'application/vnd.ajajaj.v9+json'],
            // API Platform's own routes negotiate against their own format lists, which are
            // not the resource list — imposing that one on them refuses the documentation.
            ['/openapi.json', 'application/json'],
        ] as [$uri, $accept]) {
            $this->client->request('GET', $uri, server: ['HTTP_ACCEPT' => $accept]);

            self::assertSame(
                200,
                $this->client->getResponse()->getStatusCode(),
                \sprintf('%s with Accept: %s', $uri, $accept),
            );
        }
    }

    /**
     * `/health` is documented as outside the versioned API surface: its consumers are Docker
     * healthchecks and Kubernetes probes, which cannot negotiate a media type and must not
     * start failing because the API gained a version. A listener applied to literally every
     * route silently overrode that docblock, and a probe sending any non-JSON `Accept` would
     * have marked the container unhealthy.
     */
    #[Test]
    public function a_probe_is_never_refused_whatever_it_asks_for(): void
    {
        foreach ([
            'text/csv',
            'application/vnd.ajajaj.v9+json',
            'text/html,application/xhtml+xml',
            '*/*',
        ] as $accept) {
            $this->client->request('GET', '/health', server: ['HTTP_ACCEPT' => $accept]);

            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $accept);
        }
    }

    /**
     * Accept is a list of *alternatives*, so a client offering a version we lack alongside one
     * we have is asking for something we can serve. Matching the header as one string saw only
     * the first vendor type and decided the outcome by the order the client happened to write
     * them in — the same two types listed the other way round succeeded. Harmless while the
     * negotiator had one caller; global the moment every route uses it.
     */
    #[Test]
    public function a_supported_version_anywhere_in_the_list_is_accepted(): void
    {
        foreach ([
            'application/vnd.ajajaj.v9+json;q=0.9, application/vnd.ajajaj.v1+json;q=1.0',
            'application/vnd.ajajaj.v1+json, application/vnd.ajajaj.v9+json',
            'application/vnd.ajajaj.v9+json, application/json',
        ] as $accept) {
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

    /**
     * RFC 9110 §12.5.1 makes `q=0` an explicit rejection, not the weakest preference —
     * willdurand/negotiation reads it as the latter and returns a match. So a client saying
     * "anything but JSON" was served JSON with a 200: a body it had said it would not take,
     * which is the precise failure this negotiation exists to prevent, surviving inside it.
     */
    #[Test]
    public function a_media_type_the_client_excluded_is_never_served(): void
    {
        foreach ([
            'application/vnd.ajajaj.v1+json;q=0, text/csv',
            'application/json;q=0, text/csv',
            'text/csv, */*;q=0',
        ] as $accept) {
            $this->client->request('GET', '/', server: ['HTTP_ACCEPT' => $accept]);

            self::assertSame(406, $this->client->getResponse()->getStatusCode(), $accept);
        }
    }

    /**
     * A wildcard is boilerplate the client library appended, not a preference its user
     * expressed — `curl`, Postman, Guzzle, `requests` and every browser send one unless told
     * otherwise. So it must not be read as consent to a version the client explicitly named
     * and we do not implement: that turned the negotiator's whole promise into "unless you
     * also sent a wildcard", which is most clients, including anyone exploring the API from a
     * browser while developing against it.
     *
     * A type *this route* cannot answer with is the same, for a different reason — see the
     * second case, the header a browser actually sends. `text/html` is concrete and deliberate,
     * but a JSON route cannot serve it, so it is not the alternative that makes the request
     * serveable. Which list decides that is per route, and
     * `api_platform_routes_judge_the_waiver_by_their_own_formats` pins the other side of it.
     *
     * The case that does waive it is a concrete type the route produces — see
     * `a_supported_version_anywhere_in_the_list_is_accepted`, whose
     * `v9+json, application/json` must keep answering 200. Typing that is an opinion; a
     * wildcard is a default, and `text/html` is a request this route cannot meet.
     */
    #[Test]
    public function a_wildcard_does_not_excuse_a_version_the_client_named_and_we_lack(): void
    {
        foreach ([
            'application/vnd.ajajaj.v9+json, */*',
            'application/vnd.ajajaj.v9+json, text/html;q=0.9, */*;q=0.8',
            '*/*, application/vnd.ajajaj.v9+json',
            'application/vnd.ajajaj.v9+json, application/*',
            'application/vnd.ajajaj.v9+json, text/html',
        ] as $accept) {
            // The root serves HTML too, so there `text/html` waives (ApiDocumentationAtRootTest).
            $uris = \str_contains($accept, 'text/html') ? ['/products', '/products/1560'] : ['/', '/products', '/products/1560'];

            foreach ($uris as $uri) {
                $problem = $this->problemFor($uri, $accept);

                self::assertSame(
                    '/errors/api-version-not-supported',
                    $problem['type'],
                    \sprintf('%s with Accept: %s', $uri, $accept),
                );
                self::assertSame(406, $problem['status'], \sprintf('%s with Accept: %s', $uri, $accept));
            }
        }
    }

    /**
     * The version rule is the listener's, so it holds on a write exactly as on a read.
     *
     * Every other test here issues a GET, which left the whole write path resting on the
     * assumption that a rule living in a `kernel.request` listener generalises across
     * methods. It does — but the two halves arrived from different directions, the listener
     * on `main` and the write endpoints on this branch, and nothing exercised them together.
     * That is precisely the seam where "obviously it generalises" stops being an argument.
     *
     * POST and PATCH rather than one of them: PATCH is the interesting case because it is
     * the only operation declaring `inputFormats` of its own, and a listener reading the
     * wrong list would refuse it while leaving POST working.
     */
    #[Test]
    public function a_wildcard_does_not_excuse_an_unknown_version_on_a_write_either(): void
    {
        foreach ([
            'application/vnd.ajajaj.v9+json, */*',
            'application/vnd.ajajaj.v9+json, text/html;q=0.9, */*;q=0.8',
        ] as $accept) {
            $this->client->request(
                'PATCH',
                '/products/1560',
                server: [
                    'CONTENT_TYPE' => 'application/merge-patch+json',
                    'HTTP_ACCEPT' => $accept,
                ] + $this->credential,
                content: '{"price": 51000}',
            );

            $problem = ResponseBody::json($this->client->getResponse());

            self::assertSame(406, $this->client->getResponse()->getStatusCode(), $accept);
            self::assertSame('/errors/api-version-not-supported', $problem['type'], $accept);

            $this->client->request(
                'POST',
                '/products',
                server: [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => $accept,
                ] + $this->credential,
                content: '{"price": 10000, "translations": {"cs": {"name": "N", "slug": "n"}}}',
            );

            $problem = ResponseBody::json($this->client->getResponse());

            self::assertSame(406, $this->client->getResponse()->getStatusCode(), $accept);
            self::assertSame('/errors/api-version-not-supported', $problem['type'], $accept);
        }
    }

    /**
     * A write refused for its `Accept` is refused *before* it writes.
     *
     * The version check is a `kernel.request` listener and the write happens in a state
     * processor, so the order is structural rather than incidental — but a 406 that had
     * already changed the product would be the worst kind of wrong answer, telling a client
     * nothing happened while the catalogue disagreed. Cheap to pin, and it pins the ordering
     * rather than the listener.
     */
    #[Test]
    public function a_write_refused_for_its_accept_header_changed_nothing(): void
    {
        $this->client->request(
            'PATCH',
            '/products/1560',
            server: [
                'CONTENT_TYPE' => 'application/merge-patch+json',
                'HTTP_ACCEPT' => 'application/vnd.ajajaj.v9+json, */*',
            ] + $this->credential,
            content: '{"price": 999000}',
        );

        self::assertSame(406, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/products/1560');

        $product = ResponseBody::json($this->client->getResponse());

        self::assertSame(47000, $product['price'], 'The refused patch must not have been applied.');
    }

    /**
     * Echoing the request's own media type back as `Accept` is refused, and says which kind.
     *
     * `application/merge-patch+json` is an *input* format — the response to a patch is an
     * ordinary product representation — so a client that mirrors its `Content-Type` into
     * `Accept` is asking for a type this route cannot produce. That is a plausible mistake
     * rather than an exotic one, and it answers `api-format-not-supported`, not
     * `api-version-not-supported`: the remedies differ, which is the whole reason those are two
     * types. Pinned because it was previously emergent behaviour nothing had decided.
     */
    #[Test]
    public function a_patch_asking_for_merge_patch_back_is_refused_as_a_format(): void
    {
        $this->client->request(
            'PATCH',
            '/products/1560',
            server: [
                'CONTENT_TYPE' => 'application/merge-patch+json',
                'HTTP_ACCEPT' => 'application/merge-patch+json',
            ] + $this->credential,
            content: '{"price": 51000}',
        );

        $problem = ResponseBody::json($this->client->getResponse());

        self::assertSame(406, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/api-format-not-supported', $problem['type']);

        // A wildcard beside it is a genuine alternative the route can serve, so the same
        // client adding `*/*` gets its patch applied rather than a second refusal.
        $this->client->request(
            'PATCH',
            '/products/1560',
            server: [
                'CONTENT_TYPE' => 'application/merge-patch+json',
                'HTTP_ACCEPT' => 'application/merge-patch+json, */*',
            ] + $this->credential,
            content: '{"price": 51000}',
        );

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The ordering the docblock already argues for, now true of the wildcard too: before this,
     * `*\/*, …v1+json` and `…v1+json, *\/*` both answered 200, but only the second had looked
     * at the version at all — the first stopped at the wildcard. Listing the same alternatives
     * either way round must reach the same answer.
     */
    #[Test]
    public function a_wildcard_before_a_supported_version_still_serves_it(): void
    {
        foreach ([
            '*/*, ' . ApiVersion::default()->mediaType(),
            ApiVersion::default()->mediaType() . ', */*',
        ] as $accept) {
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

    /**
     * The neighbouring cases that were already right, and are the easiest to regress while
     * fixing the one that was not. A `q=0` wildcard is an explicit rejection rather than a
     * suppressor, and a genuine alternative — a version we *do* have, listed beside one we do
     * not — is a request we serve. Both answered correctly before this change and must go on
     * doing so.
     */
    #[Test]
    public function refusing_a_wildcard_leaves_the_neighbouring_cases_alone(): void
    {
        foreach ([
            ['application/vnd.ajajaj.v9+json, */*;q=0', 406],
            ['application/vnd.ajajaj.v9+json;q=0.9, application/vnd.ajajaj.v1+json;q=1.0', 200],
        ] as [$accept, $expected]) {
            foreach (['/', '/products', '/products/1560'] as $uri) {
                $this->client->request('GET', $uri, server: ['HTTP_ACCEPT' => $accept]);

                self::assertSame(
                    $expected,
                    $this->client->getResponse()->getStatusCode(),
                    \sprintf('%s with Accept: %s', $uri, $accept),
                );
            }
        }
    }

    /**
     * One header, one answer, across every route that serves the resource formats — the
     * property this change could most easily have broken. `/validation_errors/{id}` did break
     * it: the waiver and the format negotiator were gated on different signals, so that route
     * fell between them and answered with the format problem where the others answered with
     * the version one. Both are 406, so only the `type` shows it.
     *
     * Deliberately *not* every route. `text/html` is a type some routes can serve and these
     * cannot, so it waives there and refuses here: `/openapi`, `/errors/{status}` and the root,
     * which shows a browser the documentation, answer it rather than refusing. That is correct
     * and is pinned by `api_platform_routes_judge_the_waiver_by_their_own_formats` and
     * `ApiDocumentationAtRootTest`. The uniformity claimed here is over routes sharing a format
     * list, not over the whole router.
     */
    #[Test]
    public function routes_sharing_the_resource_formats_answer_one_type(): void
    {
        foreach (['/products', '/products/1560', '/validation_errors/abc'] as $uri) {
            $problem = $this->problemFor($uri, 'application/vnd.ajajaj.v9+json, text/html');

            self::assertSame('/errors/api-version-not-supported', $problem['type'], $uri);
            self::assertSame(406, $problem['status'], $uri);
        }
    }

    /**
     * A type nothing in this API can serve never waives, whichever route it reaches — including
     * the routes that refuse nothing themselves. Two do: an error operation renders its first
     * format rather than 406ing (`ContentNegotiationProvider` passes `$throw = !$isErrorOperation`)
     * and the not-exposed IRI stub throws before negotiating at all. Leaving their question open
     * meant nothing ever asked it, so `image/png` waived an explicitly named unsupported version.
     */
    #[Test]
    public function a_type_no_route_can_serve_never_waives(): void
    {
        foreach (['/', '/products', '/errors/404', '/.well-known/genid/x'] as $uri) {
            $this->client->request('GET', $uri, server: [
                'HTTP_ACCEPT' => 'application/vnd.ajajaj.v9+json, image/png',
            ]);

            self::assertSame(406, $this->client->getResponse()->getStatusCode(), $uri);
        }
    }

    /**
     * A wildcard only stops *suppressing* a version named in the same header — it is still a
     * client with no opinion when it names none, which is what every probe and every browser
     * hitting a URL by hand sends.
     */
    #[Test]
    public function a_wildcard_naming_no_version_is_still_served_the_default(): void
    {
        foreach (['*/*', 'application/*', 'text/html, */*;q=0.8'] as $accept) {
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

    /**
     * The waiver is a *format* question, so it must be asked against the list that governs the
     * route — and the route families do not share one. `/openapi` serves `vnd.openapi+json`, and
     * `/errors/{status}` — the path this API's `type` URIs point at — serves `problem+json`,
     * which is what a problem-aware client sends. Naming either beside an unsupported version
     * genuinely offers something that route can answer with, exactly as `application/json` does
     * on a resource route, and must be answered.
     *
     * Four drafts got the split wrong, each refusing or admitting something the last did not,
     * which is why every family is pinned here rather than only the one that motivated the fix.
     * The first held the *resource* list inside the negotiator, which runs on every route, and
     * refused `/openapi`. The second inferred the list from which `_api_*` attributes were present
     * and refused `/errors/{status}` for `problem+json`, because an error resource carries
     * `_api_resource_class` while serving none of the resource formats. The third left the
     * error routes to refuse an unserveable type themselves — which they provably never do. The
     * fourth read the global `error_formats` parameter, which is narrower than what the `Error`
     * resource declares on its own operations, and so refused `text/html` there.
     *
     * Every one of them was an inference about the route. The list is now read from the matched
     * operation, which is the same list API Platform will negotiate against itself.
     *
     * All three are the coupling `ContentNegotiationListener` and
     * `UnsupportedFormatExceptionListener` document as the thing not to do: whatever answers a
     * format question for every route at once gets the documentation and the error routes
     * wrong.
     */
    #[Test]
    public function api_platform_routes_judge_the_waiver_by_their_own_formats(): void
    {
        foreach ([
            ['/openapi', 'application/vnd.ajajaj.v9+json, application/vnd.openapi+json', 200],
            ['/errors/404', 'application/vnd.ajajaj.v9+json, application/problem+json', 200],
            ['/errors/404', 'application/problem+json', 200],
            // The three the *global* `error_formats` parameter does not list, though the Error
            // resource declares them on its own operations. Judging that route by the parameter
            // refused all three — the same failure as the two above, one level down, and the
            // reason the list is read from the operation rather than from any container
            // parameter. `text/html` is the one that matters: it is what a browser sends.
            ['/errors/404', 'application/vnd.ajajaj.v9+json, text/html', 200],
            ['/errors/404', 'application/vnd.ajajaj.v9+json, application/xml', 200],
            ['/errors/404', 'application/vnd.ajajaj.v9+json, text/xml', 200],
            // And the other direction on the same route: a type it cannot serve must not waive.
            // An error operation never refuses one itself — ContentNegotiationProvider passes
            // `$throw = !$isErrorOperation`, so it renders its first format rather than 406 —
            // which is why this list has to be supplied rather than left to the route.
            ['/errors/404', 'application/vnd.ajajaj.v9+json, text/csv', 406],
            ['/errors/404', 'application/vnd.ajajaj.v9+json, image/png', 406],
        ] as [$uri, $accept, $expected]) {
            $where = \sprintf('%s with Accept: %s', $uri, $accept);

            $this->client->request('GET', $uri, server: ['HTTP_ACCEPT' => $accept]);

            self::assertSame($expected, $this->client->getResponse()->getStatusCode(), $where);

            // Both refusals are 406, so a status-only assertion cannot tell a version problem
            // from a format one — the precise blind spot this module exists to close, and the
            // one that would let a route silently answer the wrong `type`.
            if ($expected === 406) {
                self::assertSame(
                    '/errors/api-version-not-supported',
                    ResponseBody::json($this->client->getResponse())['type'],
                    $where,
                );
            }
        }
    }

    /**
     * Only a format this deployment can actually encode may waive a version.
     *
     * The rule exists because an operation declares the formats API Platform *ships* for it, which is
     * wider than what is installed here: the `Error` resource names `jsonld` and `jsonapi`, and
     * this project registers an encoder for neither, so taking them at face value waived the
     * version and then 500ed on the way out.
     *
     * The serializer is asked directly rather than a list kept beside it, so the two cannot
     * disagree. What this pins is the *consequence* of getting it wrong, in both directions: a
     * format wrongly treated as encodable waives a version and then fails to serialize —
     * asserted by the two hypermedia types, which must refuse — and one wrongly treated as
     * unencodable refuses a request the route can serve, asserted by `xml`, which no
     * `api_platform.*_formats` parameter mentions because Symfony's serializer supplies that
     * encoder. It covers the formats the `Error` resource declares, which is where the question
     * is live; a format no operation declares cannot reach this code at all.
     */
    #[Test]
    public function only_a_format_the_api_can_encode_waives_a_version(): void
    {
        foreach ([
            // Declared by the Error resource and serializable here: must waive.
            ['application/problem+json', 200],
            ['text/html', 200],
            ['application/xml', 200],
            ['text/xml', 200],
            // Declared by it and *not* serializable here: must refuse rather than 500.
            ['application/ld+json', 406],
            ['application/vnd.api+json', 406],
        ] as [$mediaType, $expected]) {
            $this->client->request('GET', '/errors/404', server: [
                'HTTP_ACCEPT' => 'application/vnd.ajajaj.v9+json, ' . $mediaType,
            ]);

            self::assertSame(
                $expected,
                $this->client->getResponse()->getStatusCode(),
                $mediaType,
            );
        }
    }

    /**
     * `application/*` matched the Error resource's unencodable `jsonapi` first and answered 500.
     * An error operation never refuses, so a type it cannot encode gets its first format, html.
     */
    #[Test]
    public function the_error_route_answers_only_in_a_format_it_can_encode(): void
    {
        foreach (['/errors/404', '/errors/422', '/errors/500'] as $uri) {
            foreach ([
                ['application/*', 'application/problem+json'],
                ['application/ld+json', 'text/html'],
                ['application/vnd.api+json', 'text/html'],
                ['application/problem+json', 'application/problem+json'],
            ] as [$accept, $expectedType]) {
                $where = \sprintf('%s with Accept: %s', $uri, $accept);

                $this->client->request('GET', $uri, server: ['HTTP_ACCEPT' => $accept]);
                $response = $this->client->getResponse();

                self::assertSame(200, $response->getStatusCode(), $where);
                self::assertStringStartsWith($expectedType, (string) $response->headers->get('Content-Type'), $where);
            }
        }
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

    /**
     * An operation no module declared produces every version core knows, so error routes keep
     * answering a client that pins its version in every request.
     */
    #[Test]
    public function a_route_nobody_declared_versions_for_still_takes_an_explicit_version(): void
    {
        $this->client->request('GET', '/errors/404', server: ['HTTP_ACCEPT' => ApiVersion::default()->mediaType()]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /** A version some endpoint refuses is not one a client can pin to, so `/` leaves it out. */
    #[Test]
    public function the_entrypoint_publishes_only_the_versions_every_endpoint_produces(): void
    {
        $this->client->request('GET', '/', server: ['HTTP_ACCEPT' => ApiVersion::default()->mediaType()]);
        $common = self::getContainer()->get(ApiVersionSupport::class)->commonVersions();

        self::assertSame(
            \array_map(static fn(ApiVersion $version): string => $version->mediaType(), $common),
            ResponseBody::json($this->client->getResponse())['supportedVersions'] ?? null,
        );
    }
}
