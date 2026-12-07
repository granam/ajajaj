<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Api\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Exceptions\AuthenticationRequired;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * The credentials in a token request were refused: an unknown e-mail, a wrong password, a
 * deactivated account, or a refresh token that is unknown, expired or already spent.
 *
 * One answer for all of them, with nothing in `metadata`, so a caller cannot learn which
 * accounts exist or whether a stolen refresh token was ever valid.
 */
class CredentialsRejected extends UnauthorizedHttpException implements ProvidesApiProblem
{
    public function __construct(string $message = 'These credentials were not accepted.', ?\Throwable $previous = null)
    {
        parent::__construct(AuthenticationRequired::CHALLENGE, $message, $previous);
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(status: 401, metadata: new ProblemMetadata());
    }
}
