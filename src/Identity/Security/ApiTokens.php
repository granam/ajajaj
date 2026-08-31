<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Security;

/**
 * Issues an API token and reduces one to the form the database stores.
 *
 * Both halves live here so they cannot disagree: a generator and a lookup that hashed
 * differently would produce tokens nothing could ever authenticate, and the symptom — every
 * token rejected — points at the authenticator rather than at the pair.
 *
 * The plaintext token is returned exactly once, by {@see issue()}, and is never recoverable
 * afterwards. That is the property storing only a hash buys.
 */
interface ApiTokens
{
    /**
     * @return array{token: string, hash: string} the plaintext to hand over once, and what to store
     */
    public function issue(): array;

    /**
     * What to look up in the database for a token a client presented.
     */
    public function hash(string $token): string;
}
