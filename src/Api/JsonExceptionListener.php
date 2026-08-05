<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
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
 * rather than one invented here.
 */
final class JsonExceptionListener
{
    public function __construct(
        private readonly bool $debug,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();

        $statusCode = $exception instanceof HttpExceptionInterface
            ? $exception->getStatusCode()
            : Response::HTTP_INTERNAL_SERVER_ERROR;

        $problem = [
            'type' => 'about:blank',
            'title' => Response::$statusTexts[$statusCode] ?? 'Error',
            'status' => $statusCode,
            'detail' => $this->detailFor($exception, $statusCode),
        ];

        // Only in debug: a stack trace in production tells an attacker about paths,
        // versions and internal structure.
        if ($this->debug) {
            $problem['exception'] = [
                'class' => $exception::class,
                'file' => \sprintf('%s:%d', $exception->getFile(), $exception->getLine()),
            ];
        }

        $response = new JsonResponse($problem, $statusCode);
        $response->headers->set('Content-Type', 'application/problem+json');

        if ($exception instanceof HttpExceptionInterface) {
            $response->headers->add($exception->getHeaders());
        }

        $event->setResponse($response);
    }

    /**
     * A 5xx message can carry anything the code happened to throw — file paths, SQL,
     * credentials in a DSN. Only HTTP exceptions carry messages written to be read by
     * a client, so everything else is reduced to a generic line outside debug.
     */
    private function detailFor(\Throwable $exception, int $statusCode): string
    {
        if ($exception instanceof HttpExceptionInterface || $this->debug) {
            return $exception->getMessage();
        }

        return $statusCode >= 500
            ? 'An internal error occurred.'
            : $exception->getMessage();
    }
}
