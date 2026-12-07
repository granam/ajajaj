<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Token;

/**
 * A credential handed to a client once: the text to send, and how long it will work.
 */
readonly class IssuedToken
{
    public function __construct(
        public string $token,
        public \DateTimeImmutable $expiresAt,
        public int $lifetimeSeconds,
    ) {}
}
