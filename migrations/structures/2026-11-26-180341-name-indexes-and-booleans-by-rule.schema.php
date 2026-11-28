<?php

declare(strict_types=1);

use Ajajaj\Migrations\PlatformSchema;
use Ajajaj\Migrations\SchemaMigration;

/**
 * Brings hand-chosen index names and the one boolean without `is_` under
 * docs/implementation/naming.md. Everything is renamed in place, so no row is touched.
 */
return new class implements SchemaMigration {
    private const array INDEX_NAMES = [
        'product_projection' => [
            'idx_projection_filter' => 'idx_product_projection_numeric_value',
            'idx_projection_text' => 'idx_product_projection_text_value',
        ],
        'product_translation' => [
            'product_locale' => 'uniq_product_translation_product_locale',
            'locale_slug' => 'uniq_product_translation_locale_slug',
        ],
        'role_assignment' => [
            'user_role_scope' => 'uniq_role_assignment_user_role_scope',
        ],
    ];

    public function changeSchema(PlatformSchema $schema): void
    {
        foreach (self::INDEX_NAMES as $tableName => $names) {
            $table = $schema->getTable($tableName);

            foreach ($names as $oldName => $newName) {
                if ($table->hasIndex($oldName)) {
                    $table->renameIndex($oldName, $newName);
                }
            }
        }

        $variant = $schema->getTable('product_variant');

        // renameColumn() states the rename. After a drop and an add DBAL has to guess it, and a
        // guess that fails drops the values.
        if ($variant->hasColumn('available')) {
            $variant->renameColumn('available', 'is_available');
        }
    }
};
