<?php

declare(strict_types=1);

namespace Ajajaj\Api\Idempotency;

/**
 * Declared on the operation rather than inferred from the method, for the reason the listener
 * gives: "is this a POST" is nearly the right question and not the right one. Merge-patch is
 * idempotent by construction, so a PATCH needs no key today — but one computing a value from
 * the current one (`+10%` over a price list) would, and it should say so itself rather than
 * make this mechanism grow an opinion about which patches are safe.
 *
 * Carried in `extraProperties` for the same reason {@see \Ajajaj\Authorization\RequiresPermission}
 * and {@see \Ajajaj\Api\UnversionedRoute} are: `#[ApiResource]` takes Post/Patch instances in
 * `operations:`, so there is nowhere to attach another attribute — and a claim written on the
 * thing it describes cannot outlive a rename of that thing.
 */
final class AcceptsIdempotencyKey
{
    /**
     * The extraProperties key, as a constant rather than a literal, so the operation and the
     * listener reading it cannot spell it differently — a mismatch would leave the header
     * silently ignored, which is the state this whole change exists to end.
     */
    public const string KEY = 'ajajaj_accepts_idempotency_key';
}
