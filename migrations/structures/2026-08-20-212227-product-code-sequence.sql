-- The sequence product codes are drawn from. SequenceCodeGenerator also creates it with
-- CREATE SEQUENCE IF NOT EXISTS at runtime, so an existing database keeps working before
-- this runs; building it here is what lets Doctrine expect it, and doctrine:schema:validate
-- then describes the database that actually exists instead of offering to drop it.
CREATE SEQUENCE product_code_seq INCREMENT BY 1 MINVALUE 1 START 1;
