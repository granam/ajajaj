<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\RateLimit;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Tests\Identity\AuthenticatedClient;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The write rate limit through the running endpoints. The test environment allows 5 writes per
 * 60 seconds (config/packages/rate_limit.yaml), and the clock is frozen, so nothing refills
 * while a test runs.
 */
class WriteRateLimitTest extends WorkerModeWebTestCase
{
    use ClockSensitiveTrait;

    private const int BUDGET = 5;

    private KernelBrowser $client;

    private MockClock $clock;

    /** @var array<string, string> */
    private array $credential;

    /** @var list<string> */
    private array $usedIdempotencyKeys = [];

    private int $created = 0;

    protected function setUp(): void
    {
        $clock = self::mockTime('2026-01-15 10:00:00');
        \assert($clock instanceof MockClock);
        $this->clock = $clock;
        $this->client = self::createClient();
        $this->credential = AuthenticatedClient::writingProducts($this->client);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Locale('cs', default: true));
        $entityManager->flush();
        $entityManager->clear();
    }

    protected function tearDown(): void
    {
        $store = self::getContainer()->get('test.ajajaj.api.idempotency_store');

        foreach ($this->usedIdempotencyKeys as $key) {
            $store->forget($key);
        }

        parent::tearDown();
    }

    #[Test]
    public function a_write_over_the_budget_is_refused_with_a_problem_and_retry_after(): void
    {
        $this->spendBudget();

        $this->create($this->credential);

        $response = $this->client->getResponse();
        self::assertSame(429, $response->getStatusCode());
        // One write's share of the interval: 60 / 5.
        self::assertSame('12', $response->headers->get('Retry-After'));

        $problem = ResponseBody::json($response);
        self::assertSame('/errors/rate-limit-exceeded', $problem['type']);
        $metadata = $problem['metadata'];
        \assert(\is_array($metadata));
        self::assertSame(['requests' => self::BUDGET, 'seconds' => 60], $metadata['limit'] ?? null);
    }

    #[Test]
    public function waiting_retry_after_lets_the_next_write_through(): void
    {
        $this->spendBudget();
        $this->create($this->credential);
        $retryAfter = (int) $this->client->getResponse()->headers->get('Retry-After');

        $this->clock->sleep($retryAfter);
        $this->create($this->credential);

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function a_patch_spends_the_same_budget_as_a_create(): void
    {
        $code = $this->create($this->credential);

        foreach (\range(2, self::BUDGET) as $ignored) {
            $this->patch($code);
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
        }

        $this->patch($code);

        self::assertSame(429, $this->client->getResponse()->getStatusCode());
    }

    #[Test]
    public function another_account_keeps_its_own_budget(): void
    {
        $this->spendBudget();

        $this->create(AuthenticatedClient::holding($this->client, ['catalogue.product:write'], 'second@example.test'));

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
    }

    /**
     * Authorization answers first, so a refused request never reaches the limiter and cannot
     * spend the budget of the account it names.
     */
    #[Test]
    public function a_refused_credential_spends_no_budget(): void
    {
        $reader = AuthenticatedClient::holding($this->client, ['catalogue.product:read'], 'reader@example.test');

        foreach (\range(1, self::BUDGET + 1) as $ignored) {
            $this->create($reader);
            self::assertSame(403, $this->client->getResponse()->getStatusCode());
        }
    }

    /**
     * The limiter runs above the idempotency listener. Below it, the 429 would have been stored
     * under the key and replayed for the whole retention window.
     */
    #[Test]
    public function a_refused_write_leaves_its_idempotency_key_unclaimed(): void
    {
        $this->spendBudget();
        $key = 'rate-limit-' . \bin2hex(\random_bytes(8));
        $this->usedIdempotencyKeys[] = $key;

        $this->create($this->credential, $key);
        self::assertSame(429, $this->client->getResponse()->getStatusCode());

        $this->clock->sleep((int) $this->client->getResponse()->headers->get('Retry-After'));
        $this->create($this->credential, $key);

        self::assertSame(201, $this->client->getResponse()->getStatusCode());
        self::assertFalse($this->client->getResponse()->headers->has('Idempotent-Replay'));
    }

    #[Test]
    public function reads_are_not_limited(): void
    {
        $this->spendBudget();

        $this->client->request('GET', '/products', server: $this->credential);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    private function spendBudget(): void
    {
        foreach (\range(1, self::BUDGET) as $attempt) {
            $this->create($this->credential);
            self::assertSame(201, $this->client->getResponse()->getStatusCode(), "Write {$attempt} is within the budget.");
        }
    }

    /**
     * @param array<string, string> $credential
     *
     * @return string the created product's code, or '' when the write was refused
     */
    private function create(array $credential, ?string $idempotencyKey = null): string
    {
        ++$this->created;
        $server = ['CONTENT_TYPE' => 'application/json'] + $credential;

        if ($idempotencyKey !== null) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $idempotencyKey;
        }

        $this->client->request('POST', '/products', server: $server, content: (string) \json_encode([
            'price' => 30000,
            'translations' => ['cs' => ['name' => "Krém {$this->created}", 'slug' => "krem-{$this->created}"]],
        ]));

        $code = ResponseBody::json($this->client->getResponse())['code'] ?? '';

        return \is_string($code) ? $code : '';
    }

    private function patch(string $code): void
    {
        $this->client->request(
            'PATCH',
            '/products/' . $code,
            server: ['CONTENT_TYPE' => 'application/merge-patch+json'] + $this->credential,
            content: (string) \json_encode(['price' => 31000]),
        );
    }
}
