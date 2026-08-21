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
 * keeps the rebuild a `DELETE` plus one multi-row `INSERT` per batch rather than N object
 * graphs.
 */
final readonly class DoctrineProjectionWriter implements ProjectionWriter
{
    /**
     * How many parameters one projected row binds — the column list in insert() below.
     *
     * Asserted against that list by a test rather than trusted, because the two drifting
     * apart is what would quietly raise the row ceiling past what the driver accepts.
     */
    public const int PARAMETERS_PER_ROW = 8;

    /**
     * How many rows one INSERT may carry.
     *
     * PostgreSQL's wire protocol caps a statement at PARAMETER_CEILING bound parameters, so
     * the row limit is that divided by what each row binds. Written out rather than computed
     * because a constant expression may not call `intdiv()` and the division is not whole; a
     * test asserts the three numbers still agree, so the arithmetic is checked rather than
     * remembered.
     */
    public const int PARAMETER_CEILING = 65535;

    private const int ROWS_PER_STATEMENT = 8191;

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

        if ($values === []) {
            return;
        }

        // One statement per chunk rather than one per value. A rebuild writes two rows per
        // variant today, so a batch of 200 is 400 round trips written the old way and one
        // written this way — and the coordinate product only multiplies the rows.
        //
        // Chunked on *rows*, because the projector's batch size counts *variants* and the
        // two diverge exactly as the design intends them to: each variant contributes one
        // availability row plus one per price context, so the currency × group × country
        // product ProjectedContexts describes turns 200 variants into thousands of rows.
        // Past PostgreSQL's 65535-bound-parameter ceiling the driver refuses the statement —
        // and because the DELETE above has already run, those variants would be left with no
        // projection at all rather than a stale one, dropping out of every filter.
        //
        // Chunking is not the truncation ProjectedContexts forbids: every row is still
        // written, across as many statements as it takes.
        foreach (\array_chunk($values, self::ROWS_PER_STATEMENT) as $chunk) {
            $this->insert($chunk);
        }
    }

    /**
     * @param list<ProjectedValue> $values
     */
    private function insert(array $values): void
    {
        $rows = [];
        $parameters = [];
        $types = [];

        foreach ($values as $position => $value) {
            $placeholders = [];

            foreach ([
                'variantId' => [$value->variantId, ParameterType::STRING],
                'productId' => [$value->productId, ParameterType::STRING],
                'field' => [$value->field->value, ParameterType::STRING],
                'coordinates' => [$value->coordinates->canonical(), ParameterType::STRING],
                'numericValue' => [$value->numericValue, ParameterType::INTEGER],
                'textValue' => [$value->textValue, ParameterType::STRING],
                'validFrom' => [$value->validFrom, 'datetime_immutable'],
                'validUntil' => [$value->validUntil, 'datetime_immutable'],
            ] as $column => [$bound, $type]) {
                // Numbered per row, because a placeholder name may appear only once in a
                // statement — reusing `:field` across rows would bind them all to the last.
                $name = $column . '_' . $position;
                $placeholders[] = ':' . $name;
                $parameters[$name] = $bound;
                $types[$name] = $type;
            }

            $rows[] = '(' . \implode(', ', $placeholders) . ')';
        }

        $this->connection->executeStatement(
            'INSERT INTO product_projection'
            . ' (variant_id, product_id, field, coordinates, numeric_value, text_value, valid_from, valid_until)'
            . ' VALUES ' . \implode(', ', $rows),
            $parameters,
            $types,
        );
    }
}
