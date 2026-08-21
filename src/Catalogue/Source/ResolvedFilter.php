<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source;

use Ajajaj\Catalogue\Projection\ProjectedField;
use Ajajaj\Catalogue\Projection\ProjectionCoordinates;

/**
 * A constraint on a value a resolver produced, at the coordinate it was produced for.
 *
 * The coordinate is what a stored-fact filter has no need of and a resolved one cannot do
 * without: "under 500" is meaningless until it says under 500 of *what*, and comparing Czech
 * minor units against euro ones is the specific mistake this makes impossible to write.
 *
 * Carries either a range or a set of accepted values, because those are the two shapes a
 * filter over an ordered and an unordered field respectively can take. A price wants a range
 * — the bounds a shopper types, not a bucket someone chose for them — while availability
 * wants a set, since its four cases have no order to be between.
 */
final readonly class ResolvedFilter
{
    /**
     * @param list<string> $anyOf
     */
    private function __construct(
        public ProjectedField $field,
        public ProjectionCoordinates $coordinates,
        public ?Range $range,
        public array $anyOf,
    ) {}

    public static function inRange(
        ProjectedField $field,
        ProjectionCoordinates $coordinates,
        Range $range,
    ): self {
        if (!$field->isNumeric()) {
            throw new \LogicException(\sprintf(
                'Field "%s" has no order; filter it by value, not by range.',
                $field->value,
            ));
        }

        return new self($field, $coordinates, $range, []);
    }

    /**
     * Several accepted values, not one, because a facet is multi-select by default: a
     * shopper ticking both "in stock" and "on backorder" is asking for the union, and an
     * equality filter would make that two requests a client has to merge itself.
     *
     * @param list<string> $values
     */
    public static function anyOf(
        ProjectedField $field,
        ProjectionCoordinates $coordinates,
        array $values,
    ): self {
        if ($field->isNumeric()) {
            throw new \LogicException(\sprintf(
                'Field "%s" is numeric; filter it by range.',
                $field->value,
            ));
        }

        if ($values === []) {
            // An empty set matches nothing, which is never what a client meant — it is a
            // dropped parameter. Refused here rather than answered with an empty page.
            throw new \InvalidArgumentException(\sprintf(
                'Filtering "%s" by an empty set of values matches nothing.',
                $field->value,
            ));
        }

        return new self($field, $coordinates, null, $values);
    }
}
