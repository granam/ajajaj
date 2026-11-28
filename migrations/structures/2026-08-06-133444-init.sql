CREATE TABLE locale (
    code VARCHAR(12) NOT NULL,
    is_default TINYINT NOT NULL,
    parent_code VARCHAR(12) DEFAULT NULL,
    INDEX IDX_4180C6984AF6062C (parent_code),
    PRIMARY KEY (code)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin;

CREATE TABLE product (
    code VARCHAR(64) NOT NULL,
    id UUID NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE INDEX UNIQ_D34A04AD77153098 (code),
    PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin;

CREATE TABLE product_translation (
    locale VARCHAR(12) NOT NULL,
    name VARCHAR(255) NOT NULL,
    slug VARCHAR(255) NOT NULL,
    description LONGTEXT DEFAULT NULL,
    id UUID NOT NULL,
    created_at DATETIME NOT NULL,
    product_id UUID NOT NULL,
    INDEX IDX_1846DB704584665A (product_id),
    UNIQUE INDEX product_locale (product_id, locale),
    UNIQUE INDEX locale_slug (locale, slug),
    PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin;

CREATE TABLE product_variant (
    sku VARCHAR(64) NOT NULL,
    id UUID NOT NULL,
    created_at DATETIME NOT NULL,
    price_amount BIGINT NOT NULL,
    price_currency VARCHAR(3) NOT NULL,
    product_id UUID NOT NULL,
    UNIQUE INDEX UNIQ_209AA41DF9038C4 (sku),
    INDEX IDX_209AA41D4584665A (product_id),
    PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin;

ALTER TABLE locale
    ADD CONSTRAINT FK_4180C6984AF6062C FOREIGN KEY (parent_code) REFERENCES locale (code) ON DELETE SET NULL;

ALTER TABLE product_translation
    ADD CONSTRAINT FK_1846DB704584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE;

ALTER TABLE product_variant
    ADD CONSTRAINT FK_209AA41D4584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE;
