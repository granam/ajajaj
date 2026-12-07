<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\RateLimit;

use Ajajaj\Api\RateLimit\Exceptions\RateLimiterUnavailable;
use Ajajaj\Api\RateLimit\ValkeyRateLimiter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Exception\InvalidArgumentException as CacheInvalidArgumentException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\LazyProxy\Instantiator\LazyServiceInstantiator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\VarExporter\LazyObjectInterface;

class ValkeyRateLimiterTest extends RateLimiterContractTestCase
{
    protected function tearDown(): void
    {
        $valkey = self::getContainer()->get('test.ajajaj.api.rate_limit_valkey');

        foreach ($this->subjects as $subject) {
            $valkey->del('ajajaj:rate_limit:' . $subject);
        }

        parent::tearDown();
    }

    #[Test]
    public function an_unreachable_store_is_reported_as_unavailable_with_its_cause(): void
    {
        $limiter = $this->limiterOver(new class extends \Redis {
            /** @param list<mixed> $args */
            public function eval(string $script, array $args = [], int $num_keys = 0): mixed
            {
                throw new \RedisException('Connection refused');
            }
        });

        $this->expectException(RateLimiterUnavailable::class);
        $this->expectExceptionMessage('Connection refused');
        $limiter->consume($this->subject());
    }

    /**
     * The real exceptions, raised where production raises them: a connection service defined as
     * in services.yaml connects, and parses its URL, at the limiter's first call on it.
     */
    #[Test]
    #[TestWith(['redis://127.0.0.1:1', 'Redis connection failed: Connection refused'])]
    #[TestWith(['redis:?host[127.0.0.1:1]&redis_sentinel=mymaster', 'Failed to retrieve master information from sentinel'])]
    public function a_failed_connect_is_an_outage(string $url, string $cause): void
    {
        $this->expectException(RateLimiterUnavailable::class);
        $this->expectExceptionMessage($cause);
        $this->limiterOver($this->wiredConnection($url))->consume($this->subject());
    }

    #[Test]
    #[TestWith(['http://127.0.0.1:1', 'Invalid Redis DSN'])]
    #[TestWith(['redis:?host[127.0.0.1:1]&redis_cluster=1&redis_sentinel=x', 'Cannot use both'])]
    #[TestWith(['redis://127.0.0.1:1?class=Foo', 'Class "Foo" does not exist'])]
    public function a_wrong_connection_string_is_a_configuration_error_not_an_outage(string $url, string $cause): void
    {
        $this->expectException(CacheInvalidArgumentException::class);
        $this->expectExceptionMessage($cause);
        $this->limiterOver($this->wiredConnection($url))->consume($this->subject());
    }

    #[Test]
    public function a_database_index_out_of_range_is_a_configuration_error_not_an_outage(): void
    {
        $this->expectException(CacheInvalidArgumentException::class);
        $this->expectExceptionMessage('DB index is out of range');
        $this->limiterOver($this->wiredConnection($this->testValkeyUrl('', '/99')))->consume($this->subject());
    }

    /**
     * Indistinguishable from an outage, so it fails open; the test Valkey has no password, and
     * refuses any.
     */
    #[Test]
    public function a_wrong_password_is_an_outage(): void
    {
        $this->expectException(RateLimiterUnavailable::class);
        $this->expectExceptionMessage('Redis connection failed: Could not authenticate');
        $this->limiterOver($this->wiredConnection($this->testValkeyUrl(':wrong@', '')))->consume($this->subject());
    }

    /**
     * Built eagerly, the connection would connect inside the locator's get(), before the limiter
     * can catch an outage, and every limited write would fail with it.
     */
    #[Test]
    public function the_wired_connection_is_lazy(): void
    {
        $valkey = self::getContainer()->get('test.ajajaj.api.rate_limit_valkey');

        self::assertInstanceOf(LazyObjectInterface::class, $valkey);
        self::assertFalse($valkey->isLazyObjectInitialized());
    }

    /**
     * phpredis answers a refused script with false, not an exception, so the server's message is
     * read from the connection or the cause is lost.
     */
    #[Test]
    public function a_refused_script_is_reported_with_the_servers_message(): void
    {
        $limiter = $this->limiterOver(new class extends \Redis {
            /** @param list<mixed> $args */
            public function eval(string $script, array $args = [], int $num_keys = 0): mixed
            {
                return false;
            }

            public function getLastError(): string
            {
                return "READONLY You can't write against a read only replica.";
            }
        });

        $this->expectException(RateLimiterUnavailable::class);
        $this->expectExceptionMessage('READONLY');
        $limiter->consume($this->subject());
    }

    #[Test]
    public function a_missing_connection_service_is_a_programming_error_not_an_outage(): void
    {
        $limiter = new ValkeyRateLimiter(new ServiceLocator([]), $this->clock, 3, 60);

        $this->expectException(ServiceNotFoundException::class);
        $limiter->consume($this->subject());
    }

    protected function limiter(int $requests, int $intervalSeconds): ValkeyRateLimiter
    {
        $valkey = self::getContainer()->get('test.ajajaj.api.rate_limit_valkey');

        return new ValkeyRateLimiter(
            new ServiceLocator(['ajajaj.api.rate_limit_valkey' => static fn(): object => $valkey]),
            $this->clock,
            $requests,
            $intervalSeconds,
        );
    }

    private function testValkeyUrl(string $credentials, string $path): string
    {
        $url = self::getContainer()->getParameter('ajajaj.api.rate_limit.valkey_url');
        \assert(\is_string($url));
        $host = \parse_url($url, \PHP_URL_HOST);
        \assert(\is_string($host));

        return \sprintf('redis://%s%s:%d%s', $credentials, $host, \parse_url($url, \PHP_URL_PORT) ?? 6379, $path);
    }

    /**
     * A copy of the services.yaml definition, with another URL; the_wired_connection_is_lazy
     * pins the real one's laziness.
     */
    private function wiredConnection(string $url): object
    {
        $builder = new ContainerBuilder();
        $builder->setProxyInstantiator(new LazyServiceInstantiator());
        $builder->register('ajajaj.api.rate_limit_valkey', \Redis::class)
            ->setLazy(true)
            ->setPublic(true)
            ->setFactory([RedisAdapter::class, 'createConnection'])
            ->setArguments([$url, ['timeout' => 0.5, 'read_timeout' => 0.5]]);
        $builder->compile();

        return $builder->get('ajajaj.api.rate_limit_valkey');
    }

    private function limiterOver(object $valkey): ValkeyRateLimiter
    {
        return new ValkeyRateLimiter(
            new ServiceLocator(['ajajaj.api.rate_limit_valkey' => static fn(): object => $valkey]),
            $this->clock,
            3,
            60,
        );
    }
}
