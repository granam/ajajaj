<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\QueryParameter;

use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Catalogue\Api\Exception\NonScalarQueryParameter;

/**
 * Refuses array syntax on a parameter an endpoint accepts, before its value is read.
 *
 * The order is the whole mechanism. `ParameterBag::getString()` and `getInt()` throw on a
 * non-scalar value, so an array reaching them ends the request in the framework's
 * vocabulary — a `bad-request` with empty `metadata`, naming no remedy — before the
 * endpoint's own validation can say anything. Asking first is what keeps the answer in this
 * API's vocabulary.
 *
 * One pass over the whole query rather than a check per parameter, for the reason the
 * unknown-name check is also one pass: it covers a parameter declared later without its
 * author knowing this exists, and it cannot be applied to eight parameters and forgotten on
 * the ninth.
 */
interface ScalarQueryParameters
{
    /**
     * One problem per accepted parameter the client sent as an array.
     *
     * Only accepted names, because an unknown one is already refused as unknown and its
     * remedy is a different name rather than a different spelling — telling a client its
     * invented parameter also has the wrong syntax would point it at the smaller of its two
     * mistakes.
     *
     * @param array<array-key, mixed> $query as `$request->query->all()` returns it, uncoerced
     *
     * @return list<NonScalarQueryParameter>
     */
    public function refuseArrayValues(array $query, OperationName $operation): array;
}
