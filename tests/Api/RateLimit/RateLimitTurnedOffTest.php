<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\RateLimit;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Tests\Identity\AuthenticatedClient;
use Ajajaj\Tests\RateLimitTurnedOffKernel;
use Ajajaj\Tests\WorkerModeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

class RateLimitTurnedOffTest extends WorkerModeWebTestCase
{
    use ClockSensitiveTrait;

    /**
     * One more than the test environment's budget (config/packages/rate_limit.yaml).
     */
    private const int WRITES = 6;

    protected static function getKernelClass(): string
    {
        return RateLimitTurnedOffKernel::class;
    }

    #[Test]
    public function writes_past_the_configured_budget_all_succeed(): void
    {
        // Frozen, so the budget cannot refill while the writes run and pass for that reason.
        self::mockTime('2026-01-15 10:00:00');
        $client = self::createClient();
        $user = AuthenticatedClient::account($client, ['catalogue.product:write']);
        $credential = AuthenticatedClient::bearer(self::getContainer()->get('test.ajajaj.identity.access_tokens')->issue($user)->token);
        $subject = $user->getId()?->toRfc4122();
        \assert($subject !== null);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Locale('cs', default: true));
        $entityManager->flush();
        $entityManager->clear();

        foreach (\range(1, self::WRITES) as $attempt) {
            $client->request('POST', '/products', server: ['CONTENT_TYPE' => 'application/json'] + $credential, content: (string) \json_encode([
                'price' => 30000,
                'translations' => ['cs' => ['name' => "Krém {$attempt}", 'slug' => "krem-{$attempt}"]],
            ]));

            self::assertSame(201, $client->getResponse()->getStatusCode(), "Write {$attempt} succeeds.");
        }

        // Nothing counted the writes in the database either, the default store. Cast, because
        // MySQL and MariaDB answer EXISTS with 0 or 1, not a boolean.
        $counted = self::getContainer()->get(Connection::class)->fetchOne(<<<'SQL'
            SELECT EXISTS (SELECT 1 FROM rate_limit AS rate_limit_row WHERE rate_limit_row.subject = :subject)
            SQL, ['subject' => $subject]);
        self::assertFalse((bool) $counted);
    }
}
