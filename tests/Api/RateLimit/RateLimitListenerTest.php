<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\RateLimit;

use Ajajaj\Api\RateLimit\Exceptions\RateLimiterUnavailable;
use Ajajaj\Api\RateLimit\RateLimitDecision;
use Ajajaj\Api\RateLimit\RateLimiter;
use Ajajaj\Api\RateLimit\RateLimitListener;
use Ajajaj\Authorization\Viewer\Viewer;
use Ajajaj\Authorization\Viewer\ViewerResolver;
use Ajajaj\Catalogue\Api\ProductResource;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Uid\Uuid;

class RateLimitListenerTest extends KernelTestCase
{
    /**
     * The opposite of the idempotency store's 503, on purpose: losing the limiter costs
     * protection, not correctness (docs/implementation/rate-limit.md).
     */
    #[Test]
    public function an_unreachable_limiter_lets_the_write_through_and_says_so(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<mixed> */
            public array $levels = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = $level;
            }
        };

        $listener = $this->listener(
            new class implements RateLimiter {
                public function consume(string $subject): RateLimitDecision
                {
                    throw new RateLimiterUnavailable('Connection refused');
                }
            },
            Viewer::authenticated(Uuid::v7(), []),
            $logger,
        );

        $listener($this->createProductEvent());

        self::assertSame([LogLevel::ERROR], $logger->levels);
    }

    #[Test]
    public function a_limited_operation_reached_anonymously_is_a_configuration_error(): void
    {
        $listener = $this->listener(
            new class implements RateLimiter {
                public function consume(string $subject): RateLimitDecision
                {
                    throw new \LogicException('An anonymous caller must not be counted.');
                }
            },
            Viewer::anonymous(),
        );

        $this->expectExceptionMessageMatches('/must require a permission/');
        $listener($this->createProductEvent());
    }

    private function listener(RateLimiter $limiter, Viewer $viewer, ?AbstractLogger $logger = null): RateLimitListener
    {
        self::bootKernel();

        return new RateLimitListener(
            $limiter,
            new readonly class ($viewer) implements ViewerResolver {
                public function __construct(private Viewer $viewer) {}

                public function resolve(): Viewer
                {
                    return $this->viewer;
                }
            },
            self::getContainer()->get('test.ajajaj.api.operation_resolver'),
            $logger,
        );
    }

    private function createProductEvent(): RequestEvent
    {
        $request = Request::create('/products', 'POST');
        $request->attributes->set('_api_resource_class', ProductResource::class);
        $request->attributes->set('_api_operation_name', ProductResource::CREATE_OPERATION);

        return new RequestEvent(self::getContainer()->get('kernel'), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
