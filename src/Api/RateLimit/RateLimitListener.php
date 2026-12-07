<?php

declare(strict_types=1);

namespace Ajajaj\Api\RateLimit;

use Ajajaj\Api\OperationResolver;
use Ajajaj\Api\RateLimit\Exceptions\RateLimiterUnavailable;
use Ajajaj\Api\RateLimit\Exceptions\RateLimitExceeded;
use Ajajaj\Authorization\Viewer\ViewerResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Runs between authorization and idempotency, and the second half is a correctness rule: below
 * the idempotency listener a 429 would be stored as the answer to replay for the whole
 * retention window (docs/implementation/rate-limit.md).
 */
readonly class RateLimitListener
{
    public function __construct(
        private RateLimiter $limiter,
        private ViewerResolver $viewerResolver,
        private OperationResolver $operationResolver,
        private ?LoggerInterface $logger = null,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $operation = $this->operationResolver->resolve($event->getRequest());

        if ($operation === null || ($operation->getExtraProperties()[RateLimited::KEY] ?? false) !== true) {
            return;
        }

        $userId = $this->viewerResolver->resolve()->userId;

        if ($userId === null) {
            throw new \LogicException(\sprintf(
                'Operation "%s" is rate limited but lets anonymous callers through, who have no '
                . 'identity to count against. A rate-limited operation must require a permission.',
                $operation->getName() ?? $operation->getUriTemplate() ?? $operation::class,
            ));
        }

        try {
            $decision = $this->limiter->consume($userId->toRfc4122());
        } catch (RateLimiterUnavailable $failure) {
            $this->logger?->error(
                'The rate limiter failed, so a limited request ran uncounted: {reason}',
                ['reason' => $failure->getMessage(), 'exception' => $failure],
            );

            return;
        }

        if (!$decision->allowed) {
            throw new RateLimitExceeded($decision->retryAfterSeconds, $decision->requests, $decision->intervalSeconds);
        }
    }
}
