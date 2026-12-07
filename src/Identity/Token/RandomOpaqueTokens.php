<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Token;

/**
 * 256 bits from the CSPRNG, stored as its SHA-256.
 *
 * Not a password hash on purpose: there is nothing to guess in 32 random bytes, a work factor
 * would only slow every refresh, and a per-token salt would turn an index lookup into a scan.
 * The prefix lets a secret scanner recognise a leaked token, as GitHub's `ghp_` does.
 */
readonly class RandomOpaqueTokens implements OpaqueTokens
{
    private const string PREFIX = 'ajajaj_';

    private const int BYTES = 32;

    public function issue(): array
    {
        $token = self::PREFIX . \bin2hex(\random_bytes(self::BYTES));

        return ['token' => $token, 'hash' => $this->hash($token)];
    }

    public function hash(string $token): string
    {
        return \hash('sha256', $token);
    }
}
