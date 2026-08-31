<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Api\Exception;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * The request named no usable credential.
 *
 * `UnauthorizedHttpException` because it takes the challenge that becomes `WWW-Authenticate`,
 * which RFC 9110 requires on a 401 — and JsonExceptionListener already copies an
 * HttpExceptionInterface's headers onto the response, so the challenge travels without new
 * plumbing.
 *
 * Covers three cases a client cannot usefully distinguish and one it must not be told apart:
 * no header, a malformed one, and a token that does not identify anyone. Saying which would
 * tell an attacker whether a token they guessed exists.
 *
 * **The credential is never echoed into the body.** `given` names the header and stops there:
 * a problem body is logged, forwarded and pasted into issues, and a rejected token is still a
 * secret — a stolen one that failed only because the account was deactivated remains valid
 * elsewhere.
 */
final class AuthenticationRequired extends UnauthorizedHttpException implements ProvidesApiProblem
{
    private const string CHALLENGE = 'Bearer realm="ajajaj"';

    public function __construct(string $message = 'This operation needs a credential.', ?\Throwable $previous = null)
    {
        parent::__construct(self::CHALLENGE, $message, $previous);
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'authentication-required',
            title: 'Authentication required',
            status: 401,
            // The header is named without its value: a client that sent a malformed
            // Authorization header learns which header to fix, and one that sent none learns
            // which to add, while the token itself never enters a body that gets logged.
            metadata: new ProblemMetadata(given: ['header' => 'Authorization']),
        );
    }
}
