<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Builds the published error body.
 *
 * Two rules it exists to keep in one place:
 *
 *  - an exception that does not describe itself still publishes a usable `type`, derived
 *    from its status. Falling back to `about:blank` would leave a client unable to branch
 *    on precisely the errors nobody thought about;
 *  - extension members never overwrite a standard member. A carelessly named extension
 *    could otherwise rewrite `status` and make the body disagree with the HTTP status line.
 */
final readonly class Rfc9457ProblemRenderer implements ProblemRenderer
{
    public function __construct(
        private string $typeBaseUrl,
    ) {
    }

    public function render(\Throwable $exception, bool $includeInternals): array
    {
        $problem = $exception instanceof ProvidesApiProblem
            ? $exception->apiProblem()
            : $this->genericProblemFor($exception);

        $body = [
            'type' => $this->typeUri($problem->type),
            'title' => $problem->title,
            'status' => $problem->status,
            'detail' => $this->detailFor($exception, $problem->status, $includeInternals),
        ];

        // Under `metadata` rather than spread across the top level. Flat members sat beside
        // `status` and `type`, so a domain field read as part of the error envelope — a
        // product's `code` next to an HTTP `status` looks like a response code and is not
        // one. This also makes collision impossible by construction: nothing inside metadata
        // can overwrite a standard member.
        //
        // Deliberately not named `errors`: this body carries exactly one error. RFC 9457's
        // `errors` extension is an array of *distinct* failures, which is a different thing
        // and is what the write API will publish when one request fails in several places.
        $metadata = $problem->metadata?->toArray() ?? [];

        if ($metadata !== []) {
            $body['metadata'] = $metadata;
        }

        if ($includeInternals) {
            $body['exception'] = [
                'class' => $exception::class,
                'file' => \sprintf('%s:%d', $exception->getFile(), $exception->getLine()),
            ];
        }

        return $body;
    }

    /**
     * A type for exceptions that do not provide one, derived from the status: every error
     * is still branchable, just less specifically. `internal-server-error` says as much as
     * can honestly be said about an exception nobody anticipated.
     */
    private function genericProblemFor(\Throwable $exception): ApiProblem
    {
        $status = $exception instanceof HttpExceptionInterface
            ? $exception->getStatusCode()
            : Response::HTTP_INTERNAL_SERVER_ERROR;

        $title = Response::$statusTexts[$status] ?? 'Error';

        return new ApiProblem(
            type: \strtolower(\str_replace(' ', '-', $title)),
            title: $title,
            status: $status,
        );
    }

    private function typeUri(string $slug): string
    {
        return \rtrim($this->typeBaseUrl, '/') . '/' . $slug;
    }

    /**
     * A 5xx message can carry anything the code happened to throw — file paths, SQL,
     * credentials in a DSN. Only HTTP exceptions carry messages written to be read by a
     * client, so everything else is reduced to a generic line outside debug.
     */
    private function detailFor(\Throwable $exception, int $status, bool $includeInternals): string
    {
        if ($exception instanceof HttpExceptionInterface || $includeInternals) {
            return $exception->getMessage();
        }

        return $status >= 500
            ? 'An internal error occurred.'
            : $exception->getMessage();
    }
}
