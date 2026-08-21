-- The projection: resolved values, materialised so that whatever filters can filter on
-- them. A table of its own rather than columns on product_variant, because a projected
-- price beside price_amount makes the distinction between a resolver's answer and its input
-- invisible, and someone eventually filters the wrong one. Separated, the inputs are simply
-- not reachable from here (docs/projection.md).
--
-- The key is (variant_id, field, coordinates), not a surrogate id: a projection row's
-- identity *is* its coordinates. One variant has one price per currency, and without the
-- coordinate in the key a second currency would overwrite the first.
--
-- valid_from/valid_until are null on every row today, because P0 has no validity windows.
-- They exist anyway because the read predicate evaluates the instant rather than the
-- projector baking the window out — which is what means no job has to run when a promotion
-- starts. Retrofitting them later would mean revisiting every query that reads this table.
CREATE TABLE product_projection (
    variant_id UUID NOT NULL,
    field VARCHAR(64) NOT NULL,
    coordinates VARCHAR(255) NOT NULL,
    product_id UUID NOT NULL,
    numeric_value BIGINT DEFAULT NULL,
    text_value TEXT DEFAULT NULL,
    valid_from TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
    valid_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
    PRIMARY KEY (variant_id, field, coordinates)
);

-- Numeric and text are separately indexed because they are compared differently: a price
-- range is a numeric comparison and an availability filter an equality on a string. One
-- index over both would serve neither, since a filter always names the field and coordinate
-- first and then constrains exactly one of the two value columns.
CREATE INDEX idx_projection_filter ON product_projection (field, coordinates, numeric_value);
CREATE INDEX idx_projection_text ON product_projection (field, coordinates, text_value);

-- ON DELETE CASCADE is what makes deletion need no invalidation trigger at all: a deleted
-- variant takes its projected values with it, so the listener only ever has to handle
-- creates and updates. Declared here rather than as a Doctrine relation because
-- ProjectionRow is a mapping for the table and never an object graph — an association would
-- put derived data into the unit of work to be tracked and hydrated for no benefit.
ALTER TABLE product_projection
    ADD CONSTRAINT fk_projection_variant FOREIGN KEY (variant_id)
    REFERENCES product_variant (id) ON DELETE CASCADE;

ALTER TABLE product_projection
    ADD CONSTRAINT fk_projection_product FOREIGN KEY (product_id)
    REFERENCES product (id) ON DELETE CASCADE;
