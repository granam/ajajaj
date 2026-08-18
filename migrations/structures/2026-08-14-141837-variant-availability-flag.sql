-- NOT NULL DEFAULT true: existing variants predate the flag and were all sellable, so
-- backfilling them to false would empty the catalogue on deploy.
ALTER TABLE product_variant ADD available BOOLEAN DEFAULT true NOT NULL;
