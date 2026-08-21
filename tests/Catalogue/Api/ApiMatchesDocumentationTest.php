<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api;

use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameterRegistry;
use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Stock\Availability\Availability;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\ResponseBody;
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

        $translated = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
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

        return ResponseBody::of($this->client->getResponse());
    }

    private function validateResponseAgainstSpec(string $method, string $path, Response $response): void
    {
        // The response is converted to PSR-7 *before* the spec is fetched: fetching it
        // issues another request through the same client, which replaces the client's
        // current response — so doing it the other way round silently validates the
        // OpenAPI document against the Product schema and fails for the wrong reason.
        $psrResponse = new PsrHttpFactory()->createResponse($response);

        $validator = new ValidatorBuilder()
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
                ResponseBody::of($response),
            ));
        }

        // The validator reports a mismatch by throwing, so reaching this line is the pass.
        // Counted explicitly, because a test that asserts nothing is reported as risky.
        self::addToAssertionCount(1);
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
            '/products?countMode=maybe' => 'invalid count mode',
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
        $this->client->request('GET', '/products?limit=1&countMode=exact');

        $this->validateResponseAgainstSpec('get', '/products', $this->client->getResponse());
    }

    /**
     * @return array<string, mixed>
     */
    private function publishedSchemas(): array
    {
        $specification = \json_decode($this->publishedSpecification(), true, flags: \JSON_THROW_ON_ERROR);

        return $specification['components']['schemas'];
    }

    /**
     * The catalogue documents its own problem type, and the core envelope stays free of it.
     *
     * Asserted together because the two halves are one decision: if `product` reappeared in
     * the base schema the first assertion would still pass, and the split would have been
     * quietly undone.
     */
    #[Test]
    public function a_module_documents_its_own_problem_type_without_the_core_schema_naming_it(): void
    {
        $schemas = $this->publishedSchemas();

        self::assertArrayHasKey('ProblemProductNotFound', $schemas);

        $specific = $schemas['ProblemProductNotFound'];

        self::assertSame(['$ref' => '#/components/schemas/Problem'], $specific['allOf'][0]);
        self::assertArrayHasKey(
            'code',
            $specific['allOf'][1]['properties']['metadata']['properties']['product']['properties'],
        );

        self::assertArrayNotHasKey(
            'product',
            $schemas['Problem']['properties']['metadata']['properties'],
            'the core envelope must not name a catalogue concept',
        );
    }

    /**
     * Reflection sees `string` and would publish exactly that, which tells a client nothing
     * it can branch on. The two future states are published deliberately: a client written
     * against today's documentation must already handle them when the ledger starts returning
     * them, or adding a state becomes a breaking change.
     */
    #[Test]
    public function availability_publishes_every_state_a_client_must_handle(): void
    {
        $availability = $this->publishedSchemas()['Product']['properties']['availability'];

        // Compared against the enum itself, not a second hand-written list: a case added to
        // Availability and forgotten in the attribute must fail here rather than ship as a
        // state the documentation denies exists.
        self::assertSame(
            \array_column(Availability::cases(), 'value'),
            $availability['enum'],
        );
    }

    /**
     * Every parameter the endpoint accepts is documented, and every documented one is
     * accepted.
     *
     * The two lists are written by hand in different files, and the drift between them is
     * silent in the direction that matters: a parameter accepted but undocumented works
     * perfectly while a client generated from the spec cannot reach it, and nothing fails.
     * That is the failure this project has already had three times — documentation is
     * generated, so it looks maintained long after it stopped matching the code.
     *
     * Compared as sets rather than in order, since neither list's order is a contract.
     *
     * **Still worth asserting now that one declaration feeds both.** A declared name being
     * accepted and a declared name being documented are two different mechanisms — the
     * registry answers the provider, and a *decorator* writes `/docs`, because attribute
     * arguments must be constant expressions and a set collected from tagged services
     * cannot be written into `#[ApiResource]`. Either half can be wired wrongly on its own,
     * and this is what notices: a registry the OpenAPI factory never consults publishes a
     * spec missing every declared name, while the endpoint accepts them all.
     */
    #[Test]
    public function the_documented_query_parameters_are_exactly_the_accepted_ones(): void
    {
        $registry = self::getContainer()->get(QueryParameterRegistry::class);

        $accepted = $registry->acceptedNames(OperationName::ProductCollection);

        $specification = \json_decode($this->publishedSpecification(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($specification);

        // Narrowed where the decoded document enters typed code rather than indexed through
        // as mixed, which is what level 9 asks for everywhere outside the baseline.
        $paths = $specification['paths'];
        self::assertIsArray($paths);

        $products = $paths['/products'];
        self::assertIsArray($products);

        $get = $products['get'];
        self::assertIsArray($get);

        $parameters = $get['parameters'];
        self::assertIsArray($parameters);

        $documented = [];

        foreach ($parameters as $parameter) {
            self::assertIsArray($parameter);

            // Header parameters are negotiated rather than read from the query string, so
            // they are documented here without ever appearing in the accepted set.
            if ($parameter['in'] === 'query') {
                $documented[] = $parameter['name'];
            }
        }

        \sort($accepted);
        \sort($documented);

        self::assertSame($accepted, $documented);
    }

    /**
     * The base schema says openness is expected and bounded, rather than implying the members
     * it lists are all there are.
     */
    #[Test]
    public function the_problem_schema_states_that_unknown_metadata_members_are_expected(): void
    {
        $metadata = $this->publishedSchemas()['Problem']['properties']['metadata'];

        self::assertTrue($metadata['additionalProperties']);
        self::assertSame('^[A-Za-z][A-Za-z0-9_]{2,}$', $metadata['propertyNames']['pattern']);

        // The naming rule is what refuses a punctuated key, so it is asserted as behaviour
        // rather than trusted as a string: `product.code` must not match it.
        self::assertSame(0, \preg_match('/' . $metadata['propertyNames']['pattern'] . '/', 'product.code'));
        self::assertSame(1, \preg_match('/' . $metadata['propertyNames']['pattern'] . '/', 'productCode'));
    }
}
