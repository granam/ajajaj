<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks that the published OpenAPI document actually describes what the API returns.
 *
 * The weaker version of this test — asserting a path exists in the document — passes
 * while the schema underneath is wrong, which is the failure that matters: a client
 * generated from the spec breaks, and nothing here notices. So real responses are
 * validated field by field against the spec the API itself publishes.
 */
final class ApiMatchesDocumentationTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $czech = new Locale('cs', default: true);
        $entityManager->persist($czech);
        $entityManager->persist(new Locale('pl'));

        $translated = new Product('1560', new Money(47000, 'CZK'));
        $translated->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Popis.');
        $entityManager->persist($translated);

        $entityManager->flush();
    }

    /**
     * The spec is fetched from the running API rather than a checked-in file, so the test
     * cannot pass against a stale copy that no longer matches the code.
     */
    private function publishedSpecification(): string
    {
        $this->client->request('GET', '/docs.json');

        return $this->client->getResponse()->getContent();
    }

    private function validateResponseAgainstSpec(string $method, string $path, Response $response): void
    {
        // The response is converted to PSR-7 *before* the spec is fetched: fetching it
        // issues another request through the same client, which replaces the client's
        // current response — so doing it the other way round silently validates the
        // OpenAPI document against the Product schema and fails for the wrong reason.
        $psrResponse = (new PsrHttpFactory())->createResponse($response);

        $validator = (new ValidatorBuilder())
            ->fromJson($this->publishedSpecification())
            ->getResponseValidator();

        // The library reports "body does not match schema" and puts the useful part —
        // which field, and how — in the cause chain. Unwrapping it here is the difference
        // between a failure someone can fix and one they have to debug.
        try {
            $validator->validate(new OperationAddress($path, $method), $psrResponse);
        } catch (\Throwable $mismatch) {
            $reasons = [];

            for ($cause = $mismatch; $cause !== null; $cause = $cause->getPrevious()) {
                $reasons[] = $cause->getMessage();
            }

            self::fail(\sprintf(
                "%s %s does not match its published schema:\n  %s\n\nResponse body:\n%s",
                \strtoupper($method),
                $path,
                \implode("\n  ", $reasons),
                $response->getContent(),
            ));
        }

        self::assertTrue(true, 'The response matched the published schema.');
    }

    #[Test]
    public function a_product_response_matches_its_published_schema(): void
    {
        $this->client->request('GET', '/products/1560');

        $this->validateResponseAgainstSpec('get', '/products/{code}', $this->client->getResponse());
    }

    #[Test]
    public function a_not_found_response_matches_its_published_schema(): void
    {
        $this->client->request('GET', '/products/9999');

        $this->validateResponseAgainstSpec('get', '/products/{code}', $this->client->getResponse());
    }

    /**
     * The fallback object only appears when a field actually fell back, so it exercises a
     * different branch of the schema than the fully translated case above.
     */
    #[Test]
    public function a_fallback_response_matches_its_published_schema(): void
    {
        $this->client->request('GET', '/products/1560', server: ['HTTP_ACCEPT_LANGUAGE' => 'pl']);

        $this->validateResponseAgainstSpec('get', '/products/{code}', $this->client->getResponse());
    }

    #[Test]
    public function a_product_page_matches_its_published_schema(): void
    {
        $this->client->request('GET', '/products');

        $this->validateResponseAgainstSpec('get', '/products', $this->client->getResponse());
    }

    /**
     * Errors are the responses a client is least able to guess and most needs the spec for
     * — and they were published with no schema at all until the Problem component existed.
     * Each of these is a different error kind with different extension members, so one
     * passing says nothing about the others.
     */
    #[Test]
    public function every_kind_of_error_matches_the_published_problem_schema(): void
    {
        foreach ([
            '/products?sort=price' => 'unknown sort field',
            '/products?after=not-a-cursor' => 'unreadable cursor',
            '/products?limit=5000' => 'out-of-range limit',
            '/products?count=maybe' => 'invalid count mode',
            '/products?direction=sideways' => 'invalid direction',
            '/products?currency=EUR' => 'unpriced currency',
        ] as $uri => $kind) {
            $this->client->request('GET', $uri);

            self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode(), $kind);

            $this->validateResponseAgainstSpec('get', '/products', $this->client->getResponse());
        }
    }

    #[Test]
    public function a_missing_product_matches_the_published_problem_schema(): void
    {
        $this->client->request('GET', '/products/9999');

        $this->validateResponseAgainstSpec('get', '/products/{code}', $this->client->getResponse());
    }

    /**
     * `next` and `total` are both conditionally present, so a page that has neither and a
     * page that has both are genuinely different shapes — a schema can describe one and be
     * wrong about the other.
     */
    #[Test]
    public function a_counted_page_with_a_cursor_matches_its_published_schema(): void
    {
        $this->client->request('GET', '/products?limit=1&count=exact');

        $this->validateResponseAgainstSpec('get', '/products', $this->client->getResponse());
    }
}
