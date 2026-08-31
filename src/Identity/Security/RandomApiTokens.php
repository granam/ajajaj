<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Security;

/**
 * 256 bits from the CSPRNG, stored as its SHA-256.
 *
 * **Not a password hash, and that is deliberate rather than a shortcut.** bcrypt and argon2
 * exist to make *guessable* secrets expensive to attack; this secret is 32 random bytes, so
 * there is nothing to guess and a work factor would only make every authenticated request
 * slower. A per-token salt would also force a table scan to find the row, where an unsalted
 * digest is a unique-index lookup.
 *
 * The prefix is what makes a leaked token recognisable — in a log, a paste, a repository
 * scan — as this application's credential rather than an opaque string nobody investigates.
 * GitHub's `ghp_` convention, and the reason it exists is that secret scanners key on it.
 */
final readonly class RandomApiTokens implements ApiTokens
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
