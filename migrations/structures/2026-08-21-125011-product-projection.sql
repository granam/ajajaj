-- text_value carries a prefix length because MariaDB refuses to index a LONGTEXT whole. The
-- core's mapping declares the index without one, so doctrine:schema:validate reports it.
CREATE TABLE product_projection (
    variant_id UUID NOT NULL,
    field VARCHAR(64) NOT NULL,
    coordinates VARCHAR(255) NOT NULL,
    product_id UUID NOT NULL,
    numeric_value BIGINT DEFAULT NULL,
    text_value LONGTEXT DEFAULT NULL,
    valid_from DATETIME DEFAULT NULL,
    valid_until DATETIME DEFAULT NULL,
    INDEX IDX_1363970D3B69A9AF (variant_id),
    INDEX IDX_1363970D4584665A (product_id),
    INDEX idx_projection_filter (field, coordinates, numeric_value),
    INDEX idx_projection_text (field, coordinates, text_value(255)),
    PRIMARY KEY (variant_id, field, coordinates)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin;

ALTER TABLE product_projection
    ADD CONSTRAINT FK_1363970D3B69A9AF FOREIGN KEY (variant_id) REFERENCES product_variant (id) ON DELETE CASCADE;

ALTER TABLE product_projection
    ADD CONSTRAINT FK_1363970D4584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE;
