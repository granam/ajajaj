<?php

declare(strict_types=1);

namespace Ajajaj\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A forwarded client address is what a per-IP limit would key on, so only a proxy the
 * deployment names may set it. The kernel boots while the worker's first request is in
 * `$_SERVER`, which is why the peer is put there before booting.
 */
class ForwardedHeadersTrustTest extends KernelTestCase
{
    private const string VARIABLE = 'SYMFONY_TRUSTED_PROXIES';
    private const string PUBLIC_PEER = '203.0.113.5';
    private const string DOCKER_GATEWAY = '172.17.0.1';
    private const string FORWARDED_CLIENT = '198.51.100.7';
    private const string FORWARDED_HOST = 'forged.example';

    /**
     * @var array{mixed, mixed, string|false, mixed}
     */
    private array $savedEnvironment;

    /**
     * @var array<string>
     */
    private array $savedTrustedProxies;

    private int $savedTrustedHeaderSet;

    protected function setUp(): void
    {
        $this->savedEnvironment = [
            $_ENV[self::VARIABLE] ?? null,
            $_SERVER[self::VARIABLE] ?? null,
            \getenv(self::VARIABLE),
            $_SERVER['REMOTE_ADDR'] ?? null,
        ];
        $this->savedTrustedProxies = Request::getTrustedProxies();
        $this->savedTrustedHeaderSet = Request::getTrustedHeaderSet();
        // A boot that trusts nobody leaves the previous boot's list in place.
        Request::setTrustedProxies([], 0);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        [$environment, $server, $process, $remoteAddress] = $this->savedEnvironment;
        unset($_ENV[self::VARIABLE], $_SERVER[self::VARIABLE], $_SERVER['REMOTE_ADDR']);
        if ($environment !== null) {
            $_ENV[self::VARIABLE] = $environment;
        }
        if ($server !== null) {
            $_SERVER[self::VARIABLE] = $server;
        }
        \putenv($process === false ? self::VARIABLE : self::VARIABLE . '=' . $process);
        if ($remoteAddress !== null) {
            $_SERVER['REMOTE_ADDR'] = $remoteAddress;
        }
        // Until something sets it the set is -1, which the documented int-mask-of type does not admit.
        Request::setTrustedProxies($this->savedTrustedProxies, $this->savedTrustedHeaderSet & 0b111111);
    }

    /**
     * @return iterable<string, array{string|null, string, bool}>
     */
    public static function deployments(): iterable
    {
        yield 'no proxy named, a public client' => [null, self::PUBLIC_PEER, false];
        yield 'no proxy named, the Docker gateway' => [null, self::DOCKER_GATEWAY, false];
        yield 'empty, as .env.dist sets it' => ['', self::PUBLIC_PEER, false];
        yield 'the proxy named by address' => [self::PUBLIC_PEER, self::PUBLIC_PEER, true];
        yield 'another proxy named' => ['192.0.2.9', self::PUBLIC_PEER, false];
        yield 'private ranges, as compose.prod.yaml sets, the Docker gateway' => ['private_ranges', self::DOCKER_GATEWAY, true];
        yield 'private ranges, a public client' => ['private_ranges', self::PUBLIC_PEER, false];
    }

    #[Test]
    #[DataProvider('deployments')]
    public function forwarded_headers_count_only_from_a_named_proxy(?string $trustedProxies, string $peer, bool $forwardedIsBelieved): void
    {
        if ($trustedProxies !== null) {
            $_ENV[self::VARIABLE] = $_SERVER[self::VARIABLE] = $trustedProxies;
            \putenv(self::VARIABLE . '=' . $trustedProxies);
        } else {
            unset($_ENV[self::VARIABLE], $_SERVER[self::VARIABLE]);
            \putenv(self::VARIABLE);
        }
        $_SERVER['REMOTE_ADDR'] = $peer;
        self::bootKernel();

        $request = Request::create('http://ajajaj.test/products', server: [
            'REMOTE_ADDR' => $peer,
            'HTTP_X_FORWARDED_FOR' => self::FORWARDED_CLIENT,
            'HTTP_X_FORWARDED_HOST' => self::FORWARDED_HOST,
        ]);

        self::assertSame($forwardedIsBelieved ? self::FORWARDED_CLIENT : $peer, $request->getClientIp());
        self::assertSame($forwardedIsBelieved ? self::FORWARDED_HOST : 'ajajaj.test', $request->getHost());
    }
}
