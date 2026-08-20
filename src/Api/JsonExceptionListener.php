<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Ajajaj\Api\Problem\ProblemRenderer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Renders every uncaught exception as JSON.
 *
 * Symfony's default error renderer emits HTML, which is the wrong answer for an
 * API-only application: a client parsing JSON gets a parse error instead of the
 * status and message that would tell it what went wrong. That failure is worst
 * exactly when it matters most — while something is already broken.
 *
 * Follows RFC 9457 (problem details), so clients have a documented shape to read
 * rather than one invented here. The body itself is built by ProblemRenderer; this
 * listener owns only the HTTP concerns — status, headers, and the debug decision.
 */
final readonly class JsonExceptionListener
{
    public function __construct(
        private ProblemRenderer $renderer,
        private bool $debug,
    ) {}

    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();

        // Only in debug: a class name and source path in production tells an attacker
        // about paths, versions and internal structure.
        $problem = $this->renderer->render($exception, includeInternals: $this->debug);

        $status = $problem['status'];
        \assert(\is_int($status));

        $response = new JsonResponse($problem, $status);
        $response->headers->set('Content-Type', 'application/problem+json');

        if ($exception instanceof HttpExceptionInterface) {
            $response->headers->add($exception->getHeaders());
        }

        $event->setResponse($response);
    }
}
