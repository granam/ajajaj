<?php

declare(strict_types=1);

namespace Ajajaj\Api\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Several distinct failures in one request, published as RFC 9457's `errors` array.
 *
 * This is what that member is for — "an array that describes the details of each validation
 * error" — and the reason a multi-parameter failure is not one problem with plural metadata:
 * `type` identifies *the* problem, so two parameters failing for different reasons genuinely
 * have two types and one envelope could only ever name one of them. A client branching on
 * the envelope would handle the first and never learn about the second.
 *
 * Each member of `errors` is therefore a whole problem — its own `type`, `detail` and
 * `metadata` — and each carries the singular `given`/`expected` pair. The envelope's own
 * `type` is deliberately generic: it says "several things failed, read `errors`", which is
 * honest, and a client that does not recognise it still gets a usable status and prose.
 *
 * Thrown only when there is genuinely more than one failure. One failure stays one problem,
 * because wrapping it would make every client unwrap a single-element array forever.
 */
class RequestHasSeveralProblems extends HttpException implements ProvidesApiProblem
{
    /**
     * @param non-empty-list<ProvidesApiProblem&\Throwable> $problems
     */
    public function __construct(
        private readonly array $problems,
    ) {
        parent::__construct(
            $this->sharedStatus($problems),
            \sprintf('%d problems with this request.', \count($problems)),
        );
    }

    /**
     * Deliberately generic: it says "several things failed, read `errors`", which is all one
     * type can honestly say about a set of distinct failures. Its metadata is empty — the
     * circumstances belong to the members, and duplicating any of them here would invite a
     * client to branch on the envelope and miss the rest.
     */
    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'request-has-several-problems',
            title: 'Request has several problems',
            status: $this->getStatusCode(),
        );
    }

    /**
     * Each failure with the prose that describes it.
     *
     * Paired here rather than returning problems alone because `detail` lives on the
     * exception message, not on ApiProblem — and a member of `errors` without its own detail
     * would force a client back to the envelope's summary prose, which describes the count
     * rather than any one failure.
     *
     * @return list<array{problem: ApiProblem, detail: string}>
     */
    public function apiProblems(): array
    {
        return \array_map(
            static fn(ProvidesApiProblem&\Throwable $problem): array => [
                'problem' => $problem->apiProblem(),
                'detail' => $problem->getMessage(),
            ],
            $this->problems,
        );
    }

    /**
     * The envelope status when the failures disagree.
     *
     * They rarely do — a request is usually wrong in several ways at once, all 400 — but
     * nothing guarantees it, and an envelope must carry exactly one status. 400 is the honest
     * answer for a mixed set: every member is a client-side fault, and the specific statuses
     * remain readable on each member.
     *
     * @param non-empty-list<ProvidesApiProblem&\Throwable> $problems
     */
    private function sharedStatus(array $problems): int
    {
        $statuses = \array_unique(\array_map(
            static fn(ProvidesApiProblem $problem): int => $problem->apiProblem()->status,
            $problems,
        ));

        return \count($statuses) === 1 ? \reset($statuses) : 400;
    }
}
