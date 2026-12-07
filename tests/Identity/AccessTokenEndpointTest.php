<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Identity;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Identity\Entity\RefreshToken;
use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Token\AccessTokens;
use Ajajaj\Identity\Token\DoctrineRefreshTokens;
use Ajajaj\Identity\Token\IssuedToken;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;

/**
 * Logging in at `/auth/token`, renewing at `/auth/token/refresh`, and what neither may give away.
 */
class AccessTokenEndpointTest extends WorkerModeWebTestCase
{
    private const string EMAIL = 'editor@example.test';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Locale('cs', default: true));
        $entityManager->flush();
    }

    #[Test]
    public function logging_in_answers_a_token_pair_no_cache_may_keep(): void
    {
        AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);

        $pair = $this->logIn(self::EMAIL, AuthenticatedClient::PASSWORD);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            ['accessToken', 'tokenType', 'expiresIn', 'refreshToken', 'refreshTokenExpiresIn'],
            \array_keys($pair),
        );
        self::assertSame('Bearer', $pair['tokenType']);
        self::assertSame(600, $pair['expiresIn']);
        self::assertSame(604800, $pair['refreshTokenExpiresIn']);
        self::assertStringStartsWith('ajajaj_', $this->stringIn($pair, 'refreshToken'));
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    #[Test]
    public function the_access_token_from_a_login_authorizes_a_write(): void
    {
        AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $pair = $this->logIn(self::EMAIL, AuthenticatedClient::PASSWORD);

        $this->client->request(
            'POST',
            '/products',
            server: ['CONTENT_TYPE' => 'application/json'] + AuthenticatedClient::bearer($this->stringIn($pair, 'accessToken')),
            content: (string) \json_encode(['code' => '4001', 'price' => 100, 'translations' => ['cs' => ['name' => 'X', 'slug' => 'x-ctyri-tisice']]]),
        );

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
    }

    /**
     * Who exists and who is deactivated must not be readable from the answer: every refusal
     * is the same body, and none repeats what was sent.
     */
    #[Test]
    public function every_refused_login_answers_the_same_and_repeats_nothing(): void
    {
        AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        AuthenticatedClient::account($this->client, ['catalogue.product:write'], 'gone@example.test', active: false);

        $bodies = [];

        foreach ([
            'a wrong password' => [self::EMAIL, 'not the password at all'],
            'an unknown e-mail' => ['nobody@example.test', AuthenticatedClient::PASSWORD],
            'a deactivated account' => ['gone@example.test', AuthenticatedClient::PASSWORD],
            // A hasher refuses these without hashing, so they must not take another path for an
            // unknown e-mail: hash() throws on an over-long one, and an empty one costs nothing.
            'an empty password' => [self::EMAIL, ''],
            'an empty password for an unknown e-mail' => ['nobody@example.test', ''],
            'an over-long password' => [self::EMAIL, \str_repeat('x', 5000)],
            'an over-long password for an unknown e-mail' => ['nobody@example.test', \str_repeat('x', 5000)],
        ] as $case => [$email, $password]) {
            $this->logIn($email, $password);
            $response = $this->client->getResponse();

            self::assertSame(401, $response->getStatusCode(), $case);

            if ($password !== '') {
                self::assertStringNotContainsString($password, ResponseBody::of($response), $case);
            }

            self::assertStringNotContainsString($email, ResponseBody::of($response), $case);
            $body = ResponseBody::json($response);
            // Debug only, and naming the line that threw is what it is for; production omits it.
            unset($body['exception']);
            $bodies[] = $body;
        }

        self::assertSame('/errors/credentials-rejected', $bodies[0]['type']);
        self::assertCount(1, \array_unique(\array_map('serialize', $bodies)), 'the refusals must not differ');
    }

    #[Test]
    public function a_misspelt_member_is_refused_without_repeating_its_value(): void
    {
        $this->client->request(
            'POST',
            '/auth/token',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) \json_encode(['email' => self::EMAIL, 'pass/word' => 'my secret password']),
        );

        $response = $this->client->getResponse();
        self::assertSame(422, $response->getStatusCode());
        $body = ResponseBody::json($response);
        self::assertSame('/errors/request-has-several-problems', $body['type']);
        self::assertStringContainsString('"pointer":"\/pass~1word"', ResponseBody::of($response), 'RFC 6901 escapes the "/" of a member name');
        self::assertStringNotContainsString('my secret password', ResponseBody::of($response));
    }

    #[Test]
    public function a_refresh_spends_its_token_and_returns_a_successor(): void
    {
        AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $first = $this->stringIn($this->logIn(self::EMAIL, AuthenticatedClient::PASSWORD), 'refreshToken');

        $renewed = $this->refresh($first);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertNotSame($first, $renewed['refreshToken']);
        self::assertIsString($renewed['accessToken']);
    }

    /**
     * A refresh token presented twice was copied, and the server cannot tell the copy from the
     * original: so the chain dies, including the successor the first use returned.
     */
    #[Test]
    public function reusing_a_spent_refresh_token_revokes_its_whole_chain(): void
    {
        AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $spent = $this->stringIn($this->logIn(self::EMAIL, AuthenticatedClient::PASSWORD), 'refreshToken');
        $successor = $this->stringIn($this->refresh($spent), 'refreshToken');

        $this->refresh($spent);
        self::assertSame(401, $this->client->getResponse()->getStatusCode(), 'a spent token must be refused');
        self::assertSame('/errors/credentials-rejected', ResponseBody::json($this->client->getResponse())['type']);

        $this->refresh($successor);
        self::assertSame(401, $this->client->getResponse()->getStatusCode(), 'its successor must be revoked with it');
    }

    /**
     * Another login of the same account is another chain, and survives the revocation.
     */
    #[Test]
    public function revoking_one_chain_leaves_another_login_working(): void
    {
        AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $spent = $this->stringIn($this->logIn(self::EMAIL, AuthenticatedClient::PASSWORD), 'refreshToken');
        $otherDevice = $this->stringIn($this->logIn(self::EMAIL, AuthenticatedClient::PASSWORD), 'refreshToken');

        $this->refresh($spent);
        $this->refresh($spent);

        $this->refresh($otherDevice);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function an_expired_refresh_token_is_refused(): void
    {
        $account = AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $expired = $this->refreshTokenIssuedAt($account, $this->clockNow()->modify('-8 days'));

        $this->refresh($expired);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function a_refresh_token_not_yet_expired_is_accepted(): void
    {
        $account = AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $valid = $this->refreshTokenIssuedAt($account, $this->clockNow()->modify('-6 days'));

        $this->refresh($valid);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function a_deactivated_account_cannot_refresh(): void
    {
        AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $refreshToken = $this->stringIn($this->logIn(self::EMAIL, AuthenticatedClient::PASSWORD), 'refreshToken');

        AuthenticatedClient::deactivate($this->client, self::EMAIL);
        $this->refresh($refreshToken);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    /**
     * Otherwise a thief's successor outlives the deactivation, and works again if the account
     * is ever reactivated.
     */
    #[Test]
    public function a_replay_revokes_the_chain_of_a_deactivated_account_too(): void
    {
        AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $spent = $this->stringIn($this->logIn(self::EMAIL, AuthenticatedClient::PASSWORD), 'refreshToken');
        $this->refresh($spent);

        AuthenticatedClient::deactivate($this->client, self::EMAIL);
        $this->refresh($spent);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertSame([], $entityManager->getRepository(RefreshToken::class)->findAll(), 'the chain must be gone');
    }

    /**
     * The refusal spends the token, so the second use is the replay it would be from a thief.
     */
    #[Test]
    public function a_deactivated_account_spends_the_token_it_refuses(): void
    {
        $account = AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $unused = $this->refreshTokenIssuedAt($account, $this->clockNow());
        AuthenticatedClient::deactivate($this->client, self::EMAIL);

        $this->refresh($unused);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        $this->refresh($unused);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertSame([], $entityManager->getRepository(RefreshToken::class)->findAll(), 'the replay must revoke the chain');
    }

    /**
     * Otherwise the client never sees the successor, and its retry is taken for a replay.
     */
    #[Test]
    public function a_refresh_that_cannot_sign_leaves_its_token_unspent(): void
    {
        $account = AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $refreshToken = $this->refreshTokenIssuedAt($account, $this->clockNow());

        self::getContainer()->set('ajajaj.identity.access_tokens', new class implements AccessTokens {
            public function issue(User $user): IssuedToken
            {
                throw new \RuntimeException('The signing key is unreadable.');
            }

            public function userIdIn(string $token): string
            {
                throw new \LogicException('Not used by a refresh.');
            }
        });

        $this->refresh($refreshToken);
        self::assertSame(500, $this->client->getResponse()->getStatusCode());

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertCount(
            1,
            $entityManager->getUnitOfWork()->getIdentityMap()[RefreshToken::class] ?? [],
            'a successor rolled back must not stay managed',
        );
        $entityManager->clear();
        $stored = $entityManager->getRepository(RefreshToken::class)->findAll();
        self::assertCount(1, $stored, 'no successor may be written');
        self::assertNull($stored[0]->getUsedAt(), 'the token must stay unspent');
    }

    /**
     * A client refreshing usually still sends the access token that just expired.
     */
    #[Test]
    public function an_unusable_authorization_header_does_not_block_a_refresh(): void
    {
        AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $refreshToken = $this->stringIn($this->logIn(self::EMAIL, AuthenticatedClient::PASSWORD), 'refreshToken');

        $this->refresh($refreshToken, ['HTTP_AUTHORIZATION' => 'Bearer expired.or.forged']);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /**
     * `password_hashers: auto` promises a stronger hash once one is configured; a login is the
     * only moment the plain password is there to produce it.
     */
    #[Test]
    public function logging_in_rehashes_a_password_stored_under_outdated_settings(): void
    {
        $account = AuthenticatedClient::account($this->client, ['catalogue.product:write'], self::EMAIL);
        $outdated = (string) \password_hash(AuthenticatedClient::PASSWORD, \PASSWORD_BCRYPT, ['cost' => 5]);
        $account->setPassword($outdated);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->flush();

        $this->logIn(self::EMAIL, AuthenticatedClient::PASSWORD);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $entityManager->clear();
        $stored = $entityManager->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
        \assert($stored instanceof User);

        self::assertNotSame($outdated, $stored->getPassword());
        self::assertTrue(\password_verify(AuthenticatedClient::PASSWORD, $stored->getPassword()));
    }

    /**
     * @return array<string, mixed>
     */
    private function logIn(string $email, string $password): array
    {
        $this->client->request(
            'POST',
            '/auth/token',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) \json_encode(['email' => $email, 'password' => $password]),
        );

        return ResponseBody::json($this->client->getResponse());
    }

    /**
     * @param array<string, string> $server
     *
     * @return array<string, mixed>
     */
    private function refresh(string $refreshToken, array $server = []): array
    {
        $this->client->request(
            'POST',
            '/auth/token/refresh',
            server: ['CONTENT_TYPE' => 'application/json'] + $server,
            content: (string) \json_encode(['refreshToken' => $refreshToken]),
        );

        return ResponseBody::json($this->client->getResponse());
    }

    private function refreshTokenIssuedAt(User $user, \DateTimeImmutable $issuedAt): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $refreshTokens = new DoctrineRefreshTokens(
            $entityManager,
            self::getContainer()->get('test.ajajaj.identity.opaque_tokens'),
            new MockClock($issuedAt),
            self::getContainer()->getParameter('ajajaj.identity.refresh_token.lifetime_seconds'),
        );

        $issued = $refreshTokens->issue($user);
        $entityManager->flush();

        return $issued->token;
    }

    private function clockNow(): \DateTimeImmutable
    {
        return self::getContainer()->get('test.' . ClockInterface::class)->now();
    }

    /**
     * @param array<string, mixed> $body
     */
    private function stringIn(array $body, string $member): string
    {
        $value = $body[$member] ?? null;
        self::assertIsString($value, ResponseBody::of($this->client->getResponse()));

        return $value;
    }
}
