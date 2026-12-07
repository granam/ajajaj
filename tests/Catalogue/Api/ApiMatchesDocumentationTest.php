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
use Ajajaj\Tests\Identity\AuthenticatedClient;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks that the published OpenAPI document actually describes what the API returns.
 *
 * The weaker version of this test — asserting a path exists in the document — passes
 * while the schema underneath is wrong, which is the failure that matters: a client
 * generated from the spec breaks, and nothing here notices. So real responses are
 * validated field by field against the spec the API itself publishes.
 */
class ApiMatchesDocumentationTest extends WorkerModeWebTestCase
{
    private KernelBrowser $client;

    /** @var array<string, string> */
    private array $credential;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->credential = AuthenticatedClient::writingProducts($this->client);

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
        $this->client->request('GET', '/openapi.json');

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
     * Write responses are validated too, and they are where a stale decorator hurt most:
     * API Platform documents a write's errors with its own `Error` and `ConstraintViolation`
     * schemas unless something replaces them, so `POST /products` published a 422 shaped like
     * a ConstraintViolationList while returning an RFC 9457 problem. Nothing failed — the
     * documentation was simply wrong, which a client generated from it would discover in
     * production.
     */
    #[Test]
    public function a_created_product_matches_its_published_schema(): void
    {
        $this->client->request(
            'POST',
            '/products',
            server: ['CONTENT_TYPE' => 'application/json'] + $this->credential,
            content: (string) \json_encode([
                'code' => '3001',
                'price' => 25000,
                'translations' => ['cs' => ['name' => 'Nový', 'slug' => 'novy']],
            ]),
        );

        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        $this->validateResponseAgainstSpec('post', '/products', $this->client->getResponse());
    }

    #[Test]
    public function a_patched_product_matches_its_published_schema(): void
    {
        $this->client->request(
            'PATCH',
            '/products/1560',
            server: ['CONTENT_TYPE' => 'application/merge-patch+json'] + $this->credential,
            content: '{"price": 49000}',
        );

        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->validateResponseAgainstSpec('patch', '/products/{code}', $this->client->getResponse());
    }

    /**
     * Both the single-problem and the `errors` shapes, because they are different bodies
     * validated against the same component — and the multi-failure one is the shape RFC 9457
     * defines `errors` for and which no read endpoint had ever published.
     */
    #[Test]
    public function every_kind_of_write_error_matches_the_published_problem_schema(): void
    {
        foreach ([
            '{"price": 100, "translations": {"cs": {"name": "X", "slug": "Not A Slug"}}}' => 'one bad field',
            '{"code": "bad code", "price": 100, "translations": {"cs": {"name": "", "slug": "no"}}}' => 'several bad fields',
            '{"price": "not a number"}' => 'a value of the wrong type',
            '{"unknown": 1, "price": 100}' => 'an unknown member',
            'not json at all' => 'an unreadable body',
        ] as $body => $kind) {
            $this->client->request(
                'POST',
                '/products',
                server: ['CONTENT_TYPE' => 'application/json'] + $this->credential,
                content: $body,
            );

            self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode(), $kind);

            $this->validateResponseAgainstSpec('post', '/products', $this->client->getResponse());
        }
    }

    #[Test]
    public function a_token_pair_matches_its_published_schema(): void
    {
        AuthenticatedClient::account($this->client, ['catalogue.product:write'], 'documented@example.test');

        $this->client->request(
            'POST',
            '/auth/token',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) \json_encode(['email' => 'documented@example.test', 'password' => AuthenticatedClient::PASSWORD]),
        );
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $refreshToken = ResponseBody::json($this->client->getResponse())['refreshToken'];
        $this->validateResponseAgainstSpec('post', '/auth/token', $this->client->getResponse());

        $this->client->request(
            'POST',
            '/auth/token/refresh',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) \json_encode(['refreshToken' => $refreshToken]),
        );
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->validateResponseAgainstSpec('post', '/auth/token/refresh', $this->client->getResponse());
    }

    #[Test]
    public function every_kind_of_token_error_matches_the_published_problem_schema(): void
    {
        foreach ([
            '/auth/token' => [
                '{"email": "nobody@example.test", "password": "wrong"}' => 'refused credentials',
                '{"email": "nobody@example.test"}' => 'a missing member',
                '{"email": 1, "password": 2, "extra": 3}' => 'several bad members',
                'not json at all' => 'an unreadable body',
            ],
            '/auth/token/refresh' => [
                '{"refreshToken": "ajajaj_unknown"}' => 'an unknown refresh token',
                '{}' => 'a missing member',
            ],
        ] as $path => $bodies) {
            foreach ($bodies as $body => $kind) {
                $this->client->request('POST', $path, server: ['CONTENT_TYPE' => 'application/json'], content: $body);

                self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode(), $kind);

                $this->validateResponseAgainstSpec('post', $path, $this->client->getResponse());
            }
        }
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

    #[Test]
    public function the_unknown_filter_field_problem_documents_the_field_it_names(): void
    {
        $published = \json_encode(
            $this->publishedSchemas()['ProblemFilterFieldUnknown'] ?? null,
            \JSON_THROW_ON_ERROR,
        );

        self::assertStringContainsString('"filter":{"type":"object"', $published);
        self::assertStringContainsString('"field":{"type":"string"', $published);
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
     * The catalogue's own parameters, written out rather than read from anything.
     *
     * **A third source, and that is the whole point.** Since one declaration now feeds both
     * the accepted set and `/openapi`, asserting those two against each other compares a
     * mechanism with itself: unregister `CatalogueQueryParameters` and the endpoint accepts
     * nothing while the documentation publishes nothing, so both sides shrink together and
     * the comparison passes — verified by doing it. A literal list cannot shrink with them.
     *
     * The cost is that adding a parameter means editing this list, which is exactly the
     * friction that makes it a check: the edit is where someone confirms the new name is
     * meant to be public.
     */
    private const array EXPECTED_COLLECTION_PARAMETERS = [
        'after',
        // The wire spelling, brackets included: `availability` takes several values, and this
        // API names a multi-value parameter with a `[]` suffix. Written as sent, because that
        // is what both the allow-list and the published documentation carry.
        'availability[]',
        'countMode',
        'currency',
        'direction',
        'limit',
        'priceMax',
        'priceMin',
        'sort',
    ];

    private const array EXPECTED_PRODUCT_PARAMETERS = ['currency'];

    /**
     * Names declared by test doubles outside `Ajajaj\Catalogue`, excluded from the lists
     * above so the catalogue's own expectations do not move when a plugin declares something.
     * Asserted in its own test rather than ignored.
     */
    private const array PLUGIN_PARAMETERS = ['customerGroup', 'warehouse[]'];

    /**
     * Every parameter the endpoint accepts is documented, every documented one is accepted,
     * and both are the set this test names independently.
     *
     * Three sources, because two of them are now the same mechanism. The registry answers the
     * provider and a *decorator* writes `/openapi` — attribute arguments must be constant
     * expressions, so a set collected from tagged services cannot go into `#[ApiResource]` —
     * and either half can be wired wrongly on its own. What a self-referential comparison
     * misses is both halves failing together, which is what unregistering a declaration does.
     *
     * Compared as sets rather than in order, since no list's order is a contract.
     *
     * The plugin fixture's `customerGroup` is deliberately excluded from the literal: it is
     * declared by a test double outside `Ajajaj\Catalogue`, and the property it exists to
     * prove is that a module which cannot edit the catalogue can still add a parameter. So it
     * is asserted separately, as a name present in both derived sets and absent from this one.
     */
    #[Test]
    public function the_documented_query_parameters_are_exactly_the_accepted_ones(): void
    {
        $specification = $this->decodedSpecification();

        foreach (
            [
                ['/products', OperationName::ProductCollection, self::EXPECTED_COLLECTION_PARAMETERS],
                ['/products/{code}', OperationName::Product, self::EXPECTED_PRODUCT_PARAMETERS],
            ] as [$path, $operation, $expected]
        ) {
            $registry = self::getContainer()->get(QueryParameterRegistry::class);

            $accepted = $registry->acceptedNames($operation);
            $documented = $this->documentedQueryParameters($specification, $path);

            \sort($accepted);
            \sort($documented);

            // Everything the catalogue names must be in both, whatever else a plugin added.
            foreach ($expected as $name) {
                self::assertContains($name, $accepted, \sprintf('%s must be accepted on %s.', $name, $path));
                self::assertContains($name, $documented, \sprintf('%s must be documented on %s.', $name, $path));
            }

            // And the literal must name everything the catalogue declares, or it goes stale by
            // omission: dropping a name from it leaves the two derived sets agreeing with each
            // other and the list quietly describing less than the API accepts — the same
            // self-referential hole this literal exists to close, entered from the other side.
            // Plugin declarations are excluded, since the catalogue's list must not grow when
            // someone else declares something.
            $declaredByCatalogue = \array_values(\array_filter(
                $accepted,
                static fn(string $name): bool => !\in_array($name, self::PLUGIN_PARAMETERS, true),
            ));

            \sort($declaredByCatalogue);
            $expectedSorted = $expected;
            \sort($expectedSorted);

            self::assertSame(
                $expectedSorted,
                $declaredByCatalogue,
                \sprintf('The expected list must name every catalogue parameter on %s.', $path),
            );

            self::assertSame($accepted, $documented, \sprintf('Accepted and documented must agree on %s.', $path));
        }
    }

    /**
     * A parameter no core module declares still reaches both the accepted set and the docs.
     *
     * The mechanism's actual promise, and it cannot be shown by the catalogue's own
     * parameters — those would work just as well from a constant inside `Ajajaj\Catalogue`.
     * `PluginQueryParameters` lives outside it precisely so this asserts what a plugin gets.
     */
    #[Test]
    public function a_parameter_declared_outside_the_catalogue_is_accepted_and_documented(): void
    {
        $specification = $this->decodedSpecification();

        $registry = self::getContainer()->get(QueryParameterRegistry::class);

        self::assertContains('customerGroup', $registry->acceptedNames(OperationName::ProductCollection));
        self::assertContains('customerGroup', $this->documentedQueryParameters($specification, '/products'));
        self::assertNotContains(
            'customerGroup',
            self::EXPECTED_COLLECTION_PARAMETERS,
            'The plugin fixture must not be listed among the catalogue\'s own parameters.',
        );
    }

    /**
     * The published specification, narrowed once where it enters typed code.
     *
     * `json_decode` answers `array<mixed, mixed>`, and a JSON object's keys are strings — so
     * the claim is made here, in one place, rather than waved through at each call site.
     *
     * @return array<string, mixed>
     */
    private function decodedSpecification(): array
    {
        $specification = \json_decode($this->publishedSpecification(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($specification);

        $narrowed = [];

        foreach ($specification as $key => $value) {
            self::assertIsString($key);

            $narrowed[$key] = $value;
        }

        return $narrowed;
    }

    /**
     * The query-parameter names `/openapi` publishes for one path.
     *
     * Header parameters are negotiated rather than read from the query string, so they are
     * documented without ever appearing in an accepted set.
     *
     * @param array<string, mixed> $specification
     *
     * @return list<string>
     */
    private function documentedQueryParameters(array $specification, string $path): array
    {
        // Narrowed where the decoded document enters typed code rather than indexed through
        // as mixed, which is what level 9 asks for everywhere outside the baseline.
        $paths = $specification['paths'];
        self::assertIsArray($paths);

        $operation = $paths[$path];
        self::assertIsArray($operation);

        $get = $operation['get'];
        self::assertIsArray($get);

        $parameters = $get['parameters'];
        self::assertIsArray($parameters);

        $documented = [];

        foreach ($parameters as $parameter) {
            self::assertIsArray($parameter);

            if ($parameter['in'] === 'query') {
                $name = $parameter['name'];
                self::assertIsString($name);

                $documented[] = $name;
            }
        }

        return $documented;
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

    /**
     * The two shapes this change adds, validated against the spec the API publishes rather
     * than against what the code happens to produce.
     *
     * The failure this catches is specific: ProblemSchemaOpenApiFactory attaches the Problem
     * schema only to responses an operation *declares*, so a 401 that appears in no
     * `responses:` list is published with no schema at all — the endpoint answers correctly
     * and the documentation says nothing about it, which a generated client cannot handle.
     */
    #[Test]
    public function an_unauthenticated_write_matches_the_published_problem_schema(): void
    {
        $this->client->request(
            'POST',
            '/products',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) \json_encode([
                'code' => '3010',
                'price' => 25000,
                'translations' => ['cs' => ['name' => 'Bez klíče', 'slug' => 'bez-klice']],
            ]),
        );

        self::assertSame(401, $this->client->getResponse()->getStatusCode());

        $this->validateResponseAgainstSpec('post', '/products', $this->client->getResponse());
    }

    #[Test]
    public function a_write_without_the_permission_matches_the_published_problem_schema(): void
    {
        $this->client->request(
            'POST',
            '/products',
            server: ['CONTENT_TYPE' => 'application/json']
                + AuthenticatedClient::holding($this->client, ['catalogue.product:read'], 'reader@example.test'),
            content: (string) \json_encode([
                'code' => '3011',
                'price' => 25000,
                'translations' => ['cs' => ['name' => 'Bez práva', 'slug' => 'bez-prava']],
            ]),
        );

        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $this->validateResponseAgainstSpec('post', '/products', $this->client->getResponse());
    }

    /**
     * The module/core split, asserted from both directions.
     *
     * `permission` is authorization's word, so it is published by that module's own component
     * and must never enter the base Problem schema — which documents the envelope *and* every
     * member of `errors`, so adding it there would tell a client that a bad `limit` may carry
     * a permission. The negative half is the one that matters: without it, the positive
     * assertion would still pass if `permission` were also added to the base schema, and the
     * split would have been quietly undone.
     */
    #[Test]
    public function the_auth_problem_types_are_documented_by_their_own_modules(): void
    {
        $specification = \json_decode($this->publishedSpecification(), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($specification));

        $components = $specification['components'];
        \assert(\is_array($components));
        $schemas = $components['schemas'];
        \assert(\is_array($schemas));

        self::assertArrayHasKey('ProblemPermissionDenied', $schemas);
        self::assertArrayHasKey('ProblemAuthenticationRequired', $schemas);

        $problem = $schemas['Problem'];
        \assert(\is_array($problem));
        $baseExpected = self::nestedArray($problem, ['properties', 'metadata', 'properties', 'expected', 'properties']);

        self::assertArrayNotHasKey(
            'permission',
            $baseExpected,
            'The base Problem schema must not learn a permission: it also describes every member '
            . 'of errors, so a bad limit would appear able to carry one.',
        );
    }

    /**
     * Walks a decoded JSON document, which is `mixed` at every step by construction.
     *
     * @param array<mixed, mixed> $document
     * @param list<string>        $path
     *
     * @return array<mixed, mixed>
     */
    private static function nestedArray(array $document, array $path): array
    {
        $current = $document;

        foreach ($path as $key) {
            \assert(\is_array($current));
            $current = $current[$key] ?? [];
        }

        \assert(\is_array($current));

        return $current;
    }
}
