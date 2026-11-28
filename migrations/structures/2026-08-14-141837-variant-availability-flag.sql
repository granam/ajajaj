-- NOT NULL DEFAULT 1, as the core's migration: variants that predate the flag were all sellable.
ALTER TABLE product_variant
    ADD available TINYINT DEFAULT 1 NOT NULL;
