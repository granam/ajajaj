<?php

declare(strict_types=1);

namespace Ajajaj\Api\Idempotency;

use Ajajaj\Api\Idempotency\Exceptions\IdempotencyStoreUnavailable;
use Psr\Container\ContainerInterface;

/**
 * The P0 store: Valkey, which is already in the stack and is what a TTL store is for.
 *
 * Chosen over a table for the reason the issue gives — this is a store with an expiry, not a
 * column — and the expiry is the part that would otherwise need building: a table needs a
 * sweeper, and a sweeper nobody runs turns the retention window into "forever", so a key
 * reused a year later replays a response about a product that no longer exists.
 *
 * **`SET NX` is what makes the reservation atomic**, and it is the whole reason this class
 * exists rather than a cache-pool wrapper. `CacheInterface::get()` computes a value on a
 * miss, which is a read followed by a write with a window between them; two identical
 * requests arriving together both miss, both compute, and both create a product. `SET NX`
 * decides one winner inside the server.
 *
 * A failed reservation then reads the record back, and that read is deliberately outside the
 * atomic step: what the loser gets is either `423` or a replay, and both are answers about a
 * record that already existed before it asked. The one race left is a key completing between
 * the failed reservation and the read, which turns a `423` into a replay — the more useful of
 * the two answers, and never a second create.
 *
 * **The record is a hash rather than a string**, so that the fingerprint can be compared
 * inside Valkey without parsing JSON there. That is what lets `complete()` and `release()` be
 * compare-and-swap rather than blind writes — see {@see self::COMPARE_AND_SWAP}.
 */
readonly class ValkeyIdempotencyStore implements IdempotencyStore
{
    /**
     * Namespaced so this store can share a Valkey instance with a cache pool without either
     * being able to read the other's keys — or, worse, evict them.
     */
    private const string KEY_PREFIX = 'ajajaj:idempotency:';

    /**
     * The locator key, which is the connection's own service id rather than a short alias —
     * so the string names what it resolves to, and static analysis can follow it instead of
     * reporting an unregistered service.
     */
    private const string CONNECTION_ID = 'ajajaj.api.idempotency_valkey';

    /**
     * How long an unanswered reservation survives, as against the full retention window a
     * stored *answer* gets.
     *
     * The two differ because they fail differently. A request that dies without reaching
     * `kernel.response` — a fatal, an OOM kill, a recycled worker, a client disconnect —
     * never releases its key, and with the full window on the reservation every retry would
     * answer 423 for a day: exactly the lockout `release()` exists to prevent, reached by the
     * one route that skips it. A reservation only has to outlive an in-flight request, so
     * five minutes is generous; anything still running after that is not going to answer.
     *
     * The cost of it being too short is a duplicate create, which is why it is not shorter.
     */
    private const int RESERVATION_SECONDS = 300;

    /**
     * Replaces the record only while this request still holds the key, and deletes it only on
     * the same condition.
     *
     * The check is not paranoia about a case that cannot arise. A reservation expires and
     * Valkey evicts under memory pressure, so a stalled request can finish long after another
     * has claimed the same key and answered. An unconditional write would then replace that
     * newer answer with this older one, and the other client's retry would be replayed a
     * response naming a product it never created; an unconditional delete would remove a
     * valid answer and let a third create happen.
     *
     * Lua rather than `WATCH`/`MULTI` because a script is the only form that is atomic *and*
     * one round trip — and because a compare-and-swap written as read-then-write in PHP would
     * reintroduce exactly the window `SET NX` exists to close.
     *
     * An empty second argument means delete, because a script that took a mode argument would
     * be two scripts sharing a guard, and the guard is the only interesting part.
     */
    private const string COMPARE_AND_SWAP = <<<'LUA'
        if redis.call('HGET', KEYS[1], 'fingerprint') ~= ARGV[1] then
            return 0
        end
        if ARGV[2] == '' then
            return redis.call('DEL', KEYS[1])
        end
        redis.call('HSET', KEYS[1], 'record', ARGV[2])
        redis.call('EXPIRE', KEYS[1], tonumber(ARGV[3]))
        return 1
        LUA;

    /**
     * Claims the key, or reports what already holds it — in one round trip and one atomic
     * step, for the reason the class docblock gives.
     *
     * `HSETNX` on the fingerprint field is the claim: it succeeds only when the field is
     * absent, which for a hash means the whole record is. The expiry is set immediately
     * after, and a crash between the two is survivable in the direction that matters — the
     * key would persist, which `release()` and the retry below both handle, rather than a
     * claim being lost.
     */
    private const string RESERVE = <<<'LUA'
        if redis.call('HSETNX', KEYS[1], 'fingerprint', ARGV[1]) == 1 then
            redis.call('EXPIRE', KEYS[1], tonumber(ARGV[2]))
            return {1, '', ''}
        end
        return {0, redis.call('HGET', KEYS[1], 'fingerprint') or '',
                   redis.call('HGET', KEYS[1], 'record') or ''}
        LUA;

    /**
     * The connection is opened on first use, not injected open, and that is not laziness for
     * its own sake.
     *
     * `RedisAdapter::createConnection()` connects while it constructs, so an injected \Redis
     * makes an unreachable Valkey a fatal *for every request that touches this listener* —
     * including the overwhelming majority that carry no `Idempotency-Key` at all. Probing
     * found exactly that: with Valkey stopped, a plain `POST /products` answered 500 with the
     * connection error in `detail`, so an optional feature had taken the whole write API down
     * with it.
     *
     * A closure defers that to the first request that genuinely needs the store, where
     * failing is correct — and where {@see IdempotencyStoreUnavailable} can say so properly
     * instead of a framework error escaping.
     *
     * @param ContainerInterface $connection a locator holding the one Redis service, so
     *                                        resolving it is what opens the connection
     */
    public function __construct(
        private ContainerInterface $connection,
        private int $retentionSeconds,
    ) {}

    /**
     * Held per call rather than on the object, which is `readonly` — and which is also the
     * right shape under worker mode, where a connection cached on a resident service outlives
     * the request that opened it and is the next one's to inherit, broken or not.
     */
    private function valkey(string $key): \Redis
    {
        try {
            $valkey = $this->connection->get(self::CONNECTION_ID);

            // Resolving a lazy proxy does not connect — the first command does — so the
            // connection is proved here rather than assumed, with the failure landing inside
            // this catch instead of escaping from a later eval().
            $valkey->ping();

            return $valkey;
        } catch (\Throwable $failure) {
            throw new IdempotencyStoreUnavailable($key, $failure);
        }
    }

    public function reserve(string $key, string $fingerprint): ?IdempotencyRecord
    {
        /** @var array{0: int, 1: string, 2: string}|false $result */
        $result = $this->valkey($key)->eval(
            self::RESERVE,
            [self::KEY_PREFIX . $key, $fingerprint, (string) self::RESERVATION_SECONDS],
            1,
        );

        if (!\is_array($result)) {
            // The script did not run — Valkey is unreachable or refused it. Refusing the
            // request is the only safe answer: proceeding would create without the protection
            // the client asked for, and silently.
            throw new IdempotencyStoreUnavailable($key);
        }

        if ($result[0] === 1) {
            return null;
        }

        // No retry, and no fallback for "the key vanished between claiming and reading it":
        // Redis runs a script atomically and expires nothing mid-script, so a refused HSETNX
        // means the field is present and the HGET beside it in the same script must see it.
        //
        // An earlier draft looped twice against exactly that case and reported the key held on
        // exhaustion. Both were unreachable, which is worse than useless — a safety net nobody
        // can fall into still reads like one, and the next person would trust it.
        return $this->decode($result[1], $result[2]);
    }

    public function complete(string $key, IdempotencyRecord $record): bool
    {
        // The TTL widens to the full retention window here, because what is stored is now an
        // answer rather than a claim — and it is measured from the answer rather than from
        // when the request started, so a slow request does not get a shorter window than a
        // fast one for no reason a client could see.
        return $this->valkey($key)->eval(
            self::COMPARE_AND_SWAP,
            [
                self::KEY_PREFIX . $key,
                $record->fingerprint,
                $this->encode($record),
                (string) $this->retentionSeconds,
            ],
            1,
        ) === 1;
    }

    public function release(string $key, string $fingerprint): bool
    {
        return $this->valkey($key)->eval(
            self::COMPARE_AND_SWAP,
            [self::KEY_PREFIX . $key, $fingerprint, '', '0'],
            1,
        ) === 1;
    }

    public function forget(string $key): void
    {
        $this->valkey($key)->del(self::KEY_PREFIX . $key);
    }

    /**
     * Never null: this is only reached when the script refused the claim, which means the
     * fingerprint field was present — so an empty one would mean Valkey contradicted itself
     * inside a single atomic script.
     */
    private function decode(string $fingerprint, string $record): IdempotencyRecord
    {
        if ($fingerprint === '') {
            throw new \LogicException(
                'The reservation script refused a claim and then reported no holder, which it '
                . 'cannot do: a script runs atomically, so the field HSETNX found present is '
                . 'the field HGET reads.',
            );
        }

        if ($record === '') {
            return IdempotencyRecord::inFlight($fingerprint);
        }

        $decoded = \json_decode($record, true);

        if (!\is_array($decoded) || !\is_int($decoded['status'] ?? null) || !\is_string($decoded['body'] ?? null)) {
            // A record that cannot be read is not a record. Reporting it in flight rather than
            // completed keeps the client retrying — the answer is unavailable, not absent —
            // instead of replaying a body this store cannot reconstruct.
            return IdempotencyRecord::inFlight($fingerprint);
        }

        /** @var array<string, string> $headers */
        $headers = \is_array($decoded['headers'] ?? null) ? $decoded['headers'] : [];

        return IdempotencyRecord::completed($fingerprint, $decoded['status'], $decoded['body'], $headers);
    }

    private function encode(IdempotencyRecord $record): string
    {
        // The fingerprint is stored in its own hash field rather than here, so Valkey can
        // compare it without parsing JSON — which is what makes the compare-and-swap above a
        // single atomic step.
        // JSON_THROW_ON_ERROR rather than a cast, because `(string) false` is `''` — and the
        // script reads an empty record as "delete this key". So a body that cannot be encoded
        // (invalid UTF-8, or too deeply nested) would silently free the reservation instead of
        // storing the answer, and the client's retry would create a second product. Throwing
        // reaches the listener's guard, which logs and leaves the response alone.
        return \json_encode(
            [
                'status' => $record->status,
                'body' => $record->body,
                'headers' => $record->headers,
            ],
            \JSON_THROW_ON_ERROR,
        );
    }
}
