<?php

declare(strict_types=1);

namespace Ajajaj\Api\Idempotency;

/**
 * What is known about a key: which request claimed it, and what that request answered.
 *
 * A single type covering both states rather than two, because the distinction a caller acts
 * on is not "reserved or completed" but "is this the same request" — and the fingerprint
 * answers that in either state. A repeat of a request still in flight and a repeat of one
 * that finished are both repeats; only the reply differs.
 *
 * `$response` null means the first attempt has not finished. That is the `423 Locked` case,
 * and it is a genuine third state rather than a missing value: the key is taken, by a
 * request whose answer nobody knows yet.
 */
readonly class IdempotencyRecord
{
    /**
     * @param string                $fingerprint what the claiming request was
     * @param array<string, string> $headers     the headers worth replaying — deliberately a
     *                                           chosen few rather than the whole response's,
     *                                           since a stored `Date` or `Content-Length`
     *                                           replayed verbatim would describe the original
     *                                           moment rather than this one
     */
    private function __construct(
        public string $fingerprint,
        public ?int $status = null,
        public ?string $body = null,
        public array $headers = [],
    ) {}

    /**
     * A key claimed by a request that has not yet answered.
     */
    public static function inFlight(string $fingerprint): self
    {
        return new self($fingerprint);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function completed(
        string $fingerprint,
        int $status,
        string $body,
        array $headers = [],
    ): self {
        return new self($fingerprint, $status, $body, $headers);
    }

    public function isInFlight(): bool
    {
        return $this->status === null;
    }

    public function matchesFingerprint(string $fingerprint): bool
    {
        // Constant time, because the fingerprint is derived from a client-supplied body and
        // an attacker who could learn one by timing could craft a request that replays
        // somebody else's stored response.
        return \hash_equals($this->fingerprint, $fingerprint);
    }
}
