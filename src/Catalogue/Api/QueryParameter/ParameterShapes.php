<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\QueryParameter;

use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Catalogue\Api\QueryParameter\Exceptions\QueryParameterHasWrongShape;

/**
 * Refuses a parameter whose value arrived in the wrong shape, before that value is read.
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
interface ParameterShapes
{
    /**
     * One problem per accepted parameter whose value is the wrong shape for its name.
     *
     * Both directions, because `[]` is the API's one multi-value spelling and a spelling
     * that is merely *preferred* is not a convention: a scalar under a `[]` name is refused
     * as surely as an array under a bare one. Otherwise `?availability=in_stock` would keep
     * working, the comma form would keep being guessed at, and the published name would
     * describe one of two accepted shapes.
     *
     * Only accepted names, because an unknown one is already refused as unknown and its
     * remedy is a different name rather than a different shape — telling a client its
     * invented parameter also has the wrong shape would point it at the smaller of its two
     * mistakes.
     *
     * @param array<array-key, mixed> $query as `$request->query->all()` returns it, uncoerced
     *
     * @return list<QueryParameterHasWrongShape>
     */
    public function refuseValuesOfWrongShape(array $query, OperationName $operation): array;

    /**
     * How the client spelled one parameter, as a name it would recognise.
     *
     * Published on the interface because the unknown-name check needs the same answer: a
     * client writing `?bogus[foo]=x` must be told `bogus[foo]` is unknown, not `bogus[]` — a
     * token appearing nowhere in its query. Both checks asking one implementation is what
     * keeps the two from drifting, which they had begun to do while each spelled names its
     * own way.
     *
     * The name arrives as PHP parsed it, with the brackets already stripped — so the value's
     * shape is the only remaining evidence of how the client spelled it.
     *
     * The guarantee is "a spelling the client could have written", not "the one it did": an
     * explicit `[0]` is indistinguishable from `[]` after parsing, so `?bogus[0]=x` is
     * reported as `bogus[]`. That direction is deliberate — the genuine `[]` is by far the
     * commoner spelling, and naming it wrongly would misdirect nearly every client to
     * favour the rare one.
     */
    public function spellingOf(string|int $name, mixed $value): string;
}
