<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Token;

use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Token\Exceptions\RefreshTokenRejected;

/**
 * The long-lived credential that buys a new access token without the password.
 *
 * Every refresh spends the token it was given and returns its successor, so a copied token
 * is good for one use at most, and that use is detected (docs/implementation/authorization.md).
 */
interface RefreshTokens
{
    /**
     * Starts a new chain. The caller flushes.
     */
    public function issue(User $user): IssuedToken;

    /**
     * Spends `$presented`, writes its successor in the same chain and issues the access token,
     * all or nothing: a failure to sign leaves the token unspent, so a client retrying it is
     * not taken for a thief replaying it.
     *
     * @param \Closure(User): IssuedToken $issueAccessToken
     *
     * @throws RefreshTokenRejected when the token is unknown, expired, already spent, or its user is deactivated
     */
    public function rotate(string $presented, \Closure $issueAccessToken): RotatedRefreshToken;
}
