<?php

declare(strict_types=1);

use Ajajaj\Migrations\PlatformSchema;
use Ajajaj\Migrations\SchemaMigration;

/**
 * Indexes `product.created_at`, the default and published sort field.
 *
 * Without it every listing sorts the whole table, and the catalogue's default ordering is the
 * one request nobody has to ask for.
 *
 * The first migration of the rendered kind: it names the change and lets the connected
 * platform spell it, so the same file serves PostgreSQL and MariaDB — see
 * docs/platform-rendered-migrations.md. A `.sql` file here would have frozen one engine's
 * `CREATE INDEX` and left a port to write its own.
 */
return new class implements SchemaMigration {
    public function changeSchema(PlatformSchema $schema): void
    {
        $product = $schema->getTable('product');

        // Asked rather than assumed, because the schema handed in is the one the database
        // actually has: DBAL throws IndexAlreadyExists rather than merging, and an existing
        // database that already carries the index is exactly what a port migrates first.
        if (!$product->hasIndex('idx_product_created_at')) {
            $product->addIndex(['created_at'], 'idx_product_created_at');
        }
    }
};
