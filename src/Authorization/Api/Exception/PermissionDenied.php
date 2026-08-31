<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Api\Exception;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The credential was read and understood, and does not entitle its holder to this.
 *
 * Distinct from {@see \Ajajaj\Identity\Api\Exception\AuthenticationRequired} because the
 * remedies differ and a client must be able to tell them apart without parsing prose:
 * retrying a 401 with a credential can succeed, while retrying a 403 with the *same*
 * credential never will.
 *
 * The required permission is published under `expected`, which is where "what would have been
 * accepted" belongs. What the viewer *does* hold is deliberately not published: it tells the
 * caller nothing actionable — the remedy is to be granted the missing permission, which they
 * cannot do themselves — and enumerating someone's entitlements into an error body is a leak
 * with no upside.
 */
final class PermissionDenied extends AccessDeniedHttpException implements ProvidesApiProblem
{
    public function __construct(
        private readonly string $requiredPermission,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            \sprintf('This account may not do that: it lacks "%s".', $requiredPermission),
            $previous,
        );
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'permission-denied',
            title: 'Permission denied',
            status: 403,
            // No `given`: nothing the client *sent* was wrong. The request was well-formed and
            // the credential valid — what failed is a rule about the holder, so only the
            // `expected` half has anything to say.
            metadata: new ProblemMetadata(expected: ['permission' => $this->requiredPermission]),
        );
    }
}
