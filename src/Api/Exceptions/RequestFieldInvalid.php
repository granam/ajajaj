<?php

declare(strict_types=1);

namespace Ajajaj\Api\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * One field of a request body broke a rule.
 *
 * The body counterpart of QueryParameterInvalid, and deliberately the same shape: one type
 * covering every field, with the field named in `given.pointer`. A type per field would
 * multiply the vocabulary a client must know while telling it nothing the pointer does not.
 *
 * 422 rather than 400. The body parsed as JSON and the endpoint understood it; what failed
 * was its *content* against a rule, which is what RFC 9110 §15.5.21 reserves 422 for. A body
 * that is not JSON at all, or arrives under a media type this endpoint does not accept, is a
 * 400 — the client's remedy differs, so the status does.
 *
 * A request failing in several fields throws several of these inside RequestHasSeveralProblems, which
 * is the workload RFC 9457's `errors` array was defined for and had never carried.
 */
class RequestFieldInvalid extends UnprocessableEntityHttpException implements ProvidesApiProblem
{
    /**
     * @param string $pointer RFC 6901 JSON Pointer to the offending member, e.g.
     *                        `/translations/cs/slug`. Built by ViolationPointer rather than
     *                        written by hand, so one address never gets two spellings
     * @param mixed  $value   what the client actually sent. Scalars are published as-is;
     *                        anything structured is reduced to its type name, because a
     *                        nested object echoed into an error body can be arbitrarily large
     *                        and says less than naming its shape does
     */
    public function __construct(
        private readonly string $pointer,
        private readonly mixed $value,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'invalid-request-field',
            title: 'Invalid request field',
            status: $this->getStatusCode(),
            metadata: ProblemMetadata::forPointer($this->pointer, $this->publishableValue()),
        );
    }

    /**
     * `given.value` means "what you sent" on every problem type, so it has to stay readable
     * whatever arrived. An object or array is named by its type instead of echoed: the
     * member keeps its meaning, and an error body cannot be inflated by the request that
     * caused it.
     *
     * INF and NAN are named the same way, and the reason is not tidiness. `is_scalar(INF)` is
     * true, so an overflowing number — `1e400`, which json_decode happily returns as INF —
     * was echoed straight into the body and then threw "Inf and NaN cannot be JSON encoded"
     * while rendering it: a 500 raised by the very response that was correctly refusing the
     * request, from *any* member rather than only a numeric one. A value JSON cannot express
     * is a value this member cannot carry.
     */
    private function publishableValue(): string|int|float|bool|null
    {
        if (\is_float($this->value) && !\is_finite($this->value)) {
            return \get_debug_type($this->value);
        }

        return \is_scalar($this->value) || $this->value === null
            ? $this->value
            : \get_debug_type($this->value);
    }
}
