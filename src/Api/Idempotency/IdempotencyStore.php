<?php

declare(strict_types=1);

namespace Ajajaj\Api\Idempotency;

/**
 * An interface, because the two plausible homes differ in what they buy rather than in what
 * they mean: a TTL store expires its own rows and needs no sweeper, a table survives a
 * restart and can be read by an operator wondering what a client retried. Neither is right
 * for every deployment, and the listener above must not know which one it got.
 *
 * The operations are deliberately not a get/set pair. Deduplication is a race — two
 * identical requests arriving together is the case a naive implementation misses — so the
 * question "may I start?" has to be asked and answered in one step, or both callers read
 * "nothing recorded" and both create. {@see reserve()} is that step; the rest describe what
 * happens to a reservation afterwards.
 */
interface IdempotencyStore
{
    /**
     * Atomic by contract, not by convention: an implementation that read and then wrote
     * would let two concurrent requests both see a free key. The returned record is null
     * when the claim succeeded and the caller may proceed.
     *
     * **A reservation must expire far sooner than a stored answer**, and an implementation has
     * to arrange that itself. A request can die without ever reaching `release()` — a fatal, an
     * OOM kill, a recycled worker, a client disconnect — so a reservation living as long as the
     * retention window would answer 423 to every retry for the whole of it, which is the
     * lockout `release()` exists to prevent, reached by the one route that skips it. The
     * default store gives a claim five minutes and a stored answer the configured window.
     *
     * @param string $fingerprint what this request is, so a repeat carrying the same key can
     *                            be told from a different request reusing one
     */
    public function reserve(string $key, string $fingerprint): ?IdempotencyRecord;

    /**
     * Returns false when this request no longer held the key — its reservation lapsed, or the
     * store evicted it — so the answer was *not* recorded. Reported rather than thrown,
     * because it is not an error: it is the one case this design knowingly cannot prevent, and
     * the caller's only remedy is to say so in a log. Silently returning void would leave a
     * duplicate create with nothing explaining it.
     */
    public function complete(string $key, IdempotencyRecord $record): bool;

    /**
     * Releases a reservation whose request never produced a storable answer.
     *
     * Without this a request that died mid-flight would hold its key until the reservation
     * expired, and the client's retry — the one thing idempotency exists to serve — would
     * answer 423 in the meantime.
     *
     * **Takes the fingerprint, so a release can only remove this request's own record.** A
     * reservation can lapse, so a slow request may reach here after another has claimed the
     * key and stored a real answer; deleting that would let a third create happen. The
     * fingerprint is what an implementation compares, being what the reservation already
     * holds — there is no separate token to carry.
     */
    public function release(string $key, string $fingerprint): bool;

    /**
     * Forgets a key outright, whoever holds it.
     *
     * Separate from {@see release()} because the two answer different questions: release is a
     * request withdrawing its own claim, and must not touch a newer one's record, while this
     * is an operator — or a test between cases — saying the key should simply not exist. A
     * single method could not be both without its caller choosing, which is the choice worth
     * making explicit at the call site.
     */
    public function forget(string $key): void;
}
