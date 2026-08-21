<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Feeds `product_projection`, the table `DoctrineProductSource` joins to when it filters on
 * a resolved value.
 *
 * **Its own table, not columns on `product_variant`.** A projected value may perfectly well
 * live in a column — the rule asks whether a value is the resolver's *answer* or its
 * *input*, not which table it sits in — but a projected price beside `price_amount` makes
 * the distinction invisible, and someone eventually filters the wrong one. Separated, a
 * filter cannot reach an input by accident: the inputs are not on this table, so the wrong
 * query does not compile rather than quietly returning the wrong catalogue.
 *
 * DBAL rather than an entity, because a projection is derived data with no identity of its
 * own: nothing refers to a projection row, nothing loads one by id, and mapping it would
 * put it in the unit of work to be tracked, hydrated and flushed for no benefit. It also
 * keeps the rebuild a `DELETE` plus a multi-row `INSERT` rather than N object graphs.
 */
final readonly class DoctrineProjectionWriter implements ProjectionWriter
{
    public function __construct(
        private Connection $connection,
    ) {}

    public function replace(array $variantIds, array $values): void
    {
        if ($variantIds === []) {
            return;
        }

        // Delete-then-insert rather than upsert, because the *set* of coordinates is itself
        // part of the answer: a variant that stops being priced in EUR must lose its EUR
        // row, and an upsert would leave the stale one to be filtered on forever.
        //
        // Scoped to these variants, so re-projecting one after a price change does not empty
        // the catalogue for the moment in between.
        $this->connection->executeStatement(
            'DELETE FROM product_projection WHERE variant_id IN (:variantIds)',
            ['variantIds' => $variantIds],
            ['variantIds' => ArrayParameterType::STRING],
        );

        foreach ($values as $value) {
            $this->connection->executeStatement(
                <<<'SQL'
                    INSERT INTO product_projection
                        (variant_id, product_id, field, coordinates, numeric_value, text_value, valid_from, valid_until)
                    VALUES
                        (:variantId, :productId, :field, :coordinates, :numericValue, :textValue, :validFrom, :validUntil)
                    SQL,
                [
                    'variantId' => $value->variantId,
                    'productId' => $value->productId,
                    'field' => $value->field->value,
                    'coordinates' => $value->coordinates->canonical(),
                    'numericValue' => $value->numericValue,
                    'textValue' => $value->textValue,
                    'validFrom' => $value->validFrom,
                    'validUntil' => $value->validUntil,
                ],
                [
                    'numericValue' => ParameterType::INTEGER,
                    'validFrom' => 'datetime_immutable',
                    'validUntil' => 'datetime_immutable',
                ],
            );
        }
    }
}
