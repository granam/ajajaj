<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Token;

use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Token\Exceptions\AccessTokenRejected;

/**
 * The short-lived credential a request carries as `Authorization: Bearer …`.
 *
 * It names the user and nothing they may do: permissions are resolved from the database on
 * every request, so revoking a role works before the token expires (docs/auth.md).
 */
interface AccessTokens
{
    public function issue(User $user): IssuedToken;

    /**
     * @return string the id of the user the token was issued to
     *
     * @throws AccessTokenRejected when the token is malformed, forged, expired or not yet valid
     */
    public function userIdIn(string $token): string;
}
