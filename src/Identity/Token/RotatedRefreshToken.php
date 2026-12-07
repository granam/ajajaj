<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Token;

use Ajajaj\Identity\Entity\User;

readonly class RotatedRefreshToken
{
    public function __construct(
        public User $user,
        public IssuedToken $successor,
        public IssuedToken $accessToken,
    ) {}
}
