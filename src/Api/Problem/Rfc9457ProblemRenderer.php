<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\Exceptions\RequestHasSeveralProblems;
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
readonly class Rfc9457ProblemRenderer implements ProblemRenderer
{
    /**
     * A relative reference, which RFC 9457 permits: `type` is a URI *reference*, not
     * necessarily absolute. Deliberately carries no host, because an absolute URI built from
     * a per-deployment base gave one error kind a different identity per environment — and
     * the RFC calls a changed type URI a new problem type, so stage and production were
     * publishing what a client had to read as two unrelated errors.
     *
     * It is an identifier, not a link. §3.1.1 tells consumers not to dereference it
     * automatically, so it does not need to resolve anywhere; documentation, if it is ever
     * published per deployment, belongs in a member of its own.
     */
    private const string TYPE_BASE_PATH = '/errors';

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
        //
        // Always published, empty when the problem has no circumstances to report. An absent
        // member reads as "this build stripped something"; an empty object answers the
        // question, so nobody goes looking for what they might be missing.
        $body['metadata'] = (object) ($problem->metadata?->toArray() ?? []);

        // Only when the request genuinely failed in several places. RFC 9457 defines `errors`
        // as an array describing each validation error, so a single failure published under
        // it would say the wrong thing — and every client would unwrap a one-element array
        // forever. Each member is a whole problem, carrying the `type` a client branches on,
        // because the envelope's own type can only name one of several distinct failures.
        if ($exception instanceof RequestHasSeveralProblems) {
            $body['errors'] = \array_map(
                fn(array $each): array => [
                    'type' => $this->typeUri($each['problem']->type),
                    'title' => $each['problem']->title,
                    'status' => $each['problem']->status,
                    'detail' => $each['detail'],
                    'metadata' => (object) ($each['problem']->metadata?->toArray() ?? []),
                ],
                $exception->apiProblems(),
            );
        }

        // Debug adds members; it never removes one and never changes a member a client is
        // allowed to branch on. `detail` is the sole exception, and only because RFC 9457
        // defines it as prose consumers must not parse — which is what lets a 5xx reduce it
        // to a generic line without changing the contract.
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
        return self::TYPE_BASE_PATH . '/' . $slug;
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
