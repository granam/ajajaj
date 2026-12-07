<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Token;

/**
 * Issues a random secret and reduces one to the form the database stores.
 *
 * Both halves live here so they cannot disagree: a generator and a lookup that hashed
 * differently would make every token unusable, and the symptom would point elsewhere.
 */
interface OpaqueTokens
{
    /**
     * @return array{token: string, hash: string} the plaintext to hand over once, and what to store
     */
    public function issue(): array;

    public function hash(string $token): string;
}
