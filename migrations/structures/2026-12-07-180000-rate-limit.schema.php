<?php

declare(strict_types=1);

use Ajajaj\Migrations\PlatformSchema;
use Ajajaj\Migrations\SchemaMigration;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Types\Types;

/**
 * Where the default rate limiter counts: one row per account, so the limit needs nothing but
 * the database. Rendered per platform, so MySQL/MariaDB gets the same table.
 */
return new class implements SchemaMigration {
    public function changeSchema(PlatformSchema $schema): void
    {
        if ($schema->hasTable('rate_limit')) {
            return;
        }

        $table = $schema->createTable('rate_limit');
        $table->addColumn('subject', Types::STRING, ['length' => 255]);
        $table->addColumn('theoretical_arrival', Types::BIGINT);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('subject')->create());
    }
};
