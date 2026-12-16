<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Identity;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * That the write endpoints are no longer open, and that the reads still are.
 *
 * Both halves matter equally. The first is the security fix; the second is the thing a fix
 * like this quietly breaks — a firewall that authenticates every request would close the
 * catalogue too, and a storefront would start needing a credential to list products.
 */
class WriteEndpointsRequirePermissionTest extends WorkerModeWebTestCase
{
    private const string MERGE_PATCH = 'application/merge-patch+json';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $entityManager->persist(new Locale('cs', default: true));

        $existing = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $existing->translate('cs', 'Kolagenový krém', 'kolagenovy-krem');
        $entityManager->persist($existing);

        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    public function creating_a_product_without_a_credential_is_refused(): void
    {
        $this->post([
            'code' => '2001',
            'price' => 52000,
            'translations' => ['cs' => ['name' => 'Sérum', 'slug' => 'serum']],
        ]);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/authentication-required', $this->problem()['type']);
    }

    #[Test]
    public function patching_a_product_without_a_credential_is_refused(): void
    {
        $this->patch('1560', ['price' => 50000]);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/authentication-required', $this->problem()['type']);
    }

    /**
     * The one that would have been missed by testing an invalid body: a request that would
     * otherwise have *succeeded* must be refused, or the endpoint is still open to anyone who
     * sends a well-formed product.
     */
    #[Test]
    public function a_valid_creation_is_still_refused_without_a_credential(): void
    {
        $this->post([
            'code' => '2002',
            'price' => 52000,
            'translations' => ['cs' => ['name' => 'Sérum', 'slug' => 'serum-dva']],
        ]);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());

        // And nothing was written on the way to refusing.
        $this->client->request('GET', '/products/2002');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    /**
     * Authorization runs before the body is read, so an unauthenticated caller cannot map the
     * write contract by reading the validation errors it gets back.
     */
    #[Test]
    public function an_invalid_body_is_refused_for_being_unauthenticated_rather_than_invalid(): void
    {
        $this->post(['price' => 52000]);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/authentication-required', $this->problem()['type']);
    }

    #[Test]
    public function an_unusable_token_is_refused(): void
    {
        $this->post(
            ['code' => '2003', 'price' => 1, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'x-tri']]],
            ['HTTP_AUTHORIZATION' => 'Bearer ajajaj_not-a-real-token'],
        );

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/authentication-required', $this->problem()['type']);
    }

    /**
     * The distinction a client branches on: a 403 says retrying with this credential will
     * never help, where a 401 says sending one might.
     */
    #[Test]
    public function an_account_without_the_permission_is_refused_and_told_which_one(): void
    {
        $this->post(
            ['code' => '2004', 'price' => 1, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'x-ctyri']]],
            AuthenticatedClient::holding($this->client, ['catalogue.product:read']),
        );

        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $problem = $this->problem();
        self::assertSame('/errors/permission-denied', $problem['type']);

        $metadata = $problem['metadata'];
        \assert(\is_array($metadata));
        $expected = $metadata['expected'];
        \assert(\is_array($expected));

        self::assertSame('catalogue.product:write', $expected['permission']);
    }

    #[Test]
    public function an_account_with_the_permission_may_write(): void
    {
        $created = $this->post(
            ['code' => '2005', 'price' => 52000, 'translations' => ['cs' => ['name' => 'Sérum', 'slug' => 'serum-pet']]],
            AuthenticatedClient::writingProducts($this->client),
        );

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        self::assertSame('2005', $created['code']);
    }

    /**
     * The claim the whole design rests on: what an account may do is a row, so widening it
     * needs no code change and no redeploy — the same endpoint, the same credential shape,
     * a different grant.
     */
    #[Test]
    public function a_wildcard_grant_is_an_ordinary_row_that_satisfies_the_requirement(): void
    {
        $this->post(
            ['code' => '2006', 'price' => 1, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'x-sest']]],
            AuthenticatedClient::holding($this->client, ['*:*'], 'super@example.test'),
        );

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function an_account_with_the_permission_may_patch(): void
    {
        $this->patch('1560', ['price' => 50000], AuthenticatedClient::writingProducts($this->client));

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function listing_products_needs_no_credential(): void
    {
        $this->client->request('GET', '/products');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function reading_one_product_needs_no_credential(): void
    {
        $this->client->request('GET', '/products/1560');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function the_published_documentation_needs_no_credential(): void
    {
        $this->client->request('GET', '/openapi.json');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /**
     * Expiry is judged against the container's real clock, so the token is issued as if
     * eleven minutes ago, one past its ten-minute lifetime.
     */
    #[Test]
    public function an_expired_token_is_refused(): void
    {
        $account = AuthenticatedClient::account($this->client, ['catalogue.product:write'], 'expired@example.test');

        $this->post(
            ['code' => '2007', 'price' => 1, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'x-sedm']]],
            AuthenticatedClient::issuedAt($this->client, $account, $this->clockNow()->modify('-11 minutes')),
        );

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/authentication-required', $this->problem()['type']);
    }

    /**
     * Pinned beside the expiry test, so a guard refusing every token cannot pass it unnoticed.
     */
    #[Test]
    public function a_token_that_has_not_yet_expired_is_accepted(): void
    {
        $account = AuthenticatedClient::account($this->client, ['catalogue.product:write'], 'not-yet-expired@example.test');

        $this->post(
            ['code' => '2008', 'price' => 1, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'x-osm']]],
            AuthenticatedClient::issuedAt($this->client, $account, $this->clockNow()->modify('-9 minutes')),
        );

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The token names the user and nothing they may do, so taking a role away refuses the
     * very next request, while the token itself is still valid for minutes.
     */
    #[Test]
    public function revoking_a_role_refuses_a_token_issued_before_it(): void
    {
        $credential = AuthenticatedClient::holding($this->client, ['catalogue.product:write'], 'demoted@example.test');

        $this->post(
            ['code' => '2011', 'price' => 1, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'x-jedenact']]],
            $credential,
        );
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), 'the credential should work while the role is held');

        AuthenticatedClient::revokeRoles($this->client, 'demoted@example.test');

        $this->post(
            ['code' => '2012', 'price' => 1, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'x-dvanact']]],
            $credential,
        );

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/permission-denied', $this->problem()['type']);
    }

    /**
     * The kernel stays resident between requests, so permissions kept on a service would
     * answer the next caller.
     */
    #[Test]
    public function each_request_is_judged_by_its_own_account(): void
    {
        $writer = AuthenticatedClient::holding($this->client, ['catalogue.product:write'], 'writer@example.test');
        $reader = AuthenticatedClient::holding($this->client, ['catalogue.product:read'], 'reader@example.test');

        $this->patch('1560', ['price' => 50000], $writer);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->patch('1560', ['price' => 51000], $reader);
        self::assertSame(403, $this->client->getResponse()->getStatusCode(), 'the reader got the writer\'s permissions');

        $this->patch('1560', ['price' => 52000], $writer);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'the writer got the reader\'s permissions');
    }

    /**
     * The claim that makes this design better than reading roles out of the token: revoking
     * access takes effect on the next request, not when a credential expires.
     *
     * Medusa reads roles from the JWT's `app_metadata.roles`, so revoking one there does
     * nothing until the token expires (docs/auth.md). That is the comparison this asserts, and
     * without it the promise in AccessTokenAuthenticator's docblock is unverified.
     */
    #[Test]
    public function deactivating_an_account_stops_a_credential_issued_before_it(): void
    {
        $credential = AuthenticatedClient::holding(
            $this->client,
            ['catalogue.product:write'],
            'revoked@example.test',
        );

        $this->post(
            ['code' => '2009', 'price' => 1, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'x-devet']]],
            $credential,
        );
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), 'the credential should work while active');

        AuthenticatedClient::deactivate($this->client, 'revoked@example.test');

        $this->post(
            ['code' => '2010', 'price' => 1, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'x-deset']]],
            $credential,
        );

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame('/errors/authentication-required', $this->problem()['type']);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $server
     *
     * @return array<string, mixed>
     */
    private function post(array $body, array $server = []): array
    {
        $this->client->request(
            'POST',
            '/products',
            server: ['CONTENT_TYPE' => 'application/json'] + $server,
            content: (string) \json_encode($body),
        );

        return ResponseBody::json($this->client->getResponse());
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $server
     *
     * @return array<string, mixed>
     */
    private function patch(string $code, array $body, array $server = []): array
    {
        $this->client->request(
            'PATCH',
            '/products/' . $code,
            server: ['CONTENT_TYPE' => self::MERGE_PATCH] + $server,
            content: (string) \json_encode($body),
        );

        return ResponseBody::json($this->client->getResponse());
    }

    /**
     * The instant the authenticator will compare a token's expiry against.
     *
     * Read from the container rather than constructed, so the two cannot disagree: the clock
     * rule means every instant in the application comes from this service, and a test that
     * built its own would be asserting against a different notion of now.
     */
    private function clockNow(): \DateTimeImmutable
    {
        return self::getContainer()->get('test.' . ClockInterface::class)->now();
    }

    /**
     * @return array<string, mixed>
     */
    private function problem(): array
    {
        return ResponseBody::json($this->client->getResponse());
    }
}
