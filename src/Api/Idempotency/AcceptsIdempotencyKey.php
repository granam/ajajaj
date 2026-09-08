<?php

declare(strict_types=1);

namespace Ajajaj\Api\Idempotency;

/**
 * Declared on the operation rather than inferred from the method: "is this a POST" is nearly
 * the right question and not the right one. Merge-patch is idempotent by construction, so a
 * PATCH needs no key today — but one computing a value from the current one (`+10%` over a
 * price list) would, and it should say so itself rather than make this mechanism grow an
 * opinion about which patches are safe.
 *
 * Carried in `extraProperties` for the reason {@see \Ajajaj\Authorization\RequiresPermission}
 * records.
 */
final class AcceptsIdempotencyKey
{
    public const string KEY = 'ajajaj_accepts_idempotency_key';
}
