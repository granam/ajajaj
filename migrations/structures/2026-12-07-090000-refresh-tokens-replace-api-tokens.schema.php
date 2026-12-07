<?php

declare(strict_types=1);

use Ajajaj\Migrations\PlatformSchema;
use Ajajaj\Migrations\SchemaMigration;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;

/**
 * Requests now carry a signed access token, so the opaque API tokens go, with every token
 * issued so far: their holders log in at POST /auth/token. Refresh tokens take their place.
 */
return new class implements SchemaMigration {
    public function changeSchema(PlatformSchema $schema): void
    {
        if ($schema->hasTable('user_api_token')) {
            $schema->dropTable('user_api_token');
        }

        if ($schema->hasTable('refresh_token')) {
            return;
        }

        $refreshToken = $schema->createTable('refresh_token');
        $refreshToken->addColumn('id', 'uuid');
        $refreshToken->addColumn('created_at', 'datetime_immutable');
        $refreshToken->addColumn('user_id', 'uuid');
        $refreshToken->addColumn('token_hash', 'string', ['length' => 64]);
        $refreshToken->addColumn('family', 'guid');
        $refreshToken->addColumn('expires_at', 'datetime_immutable');
        $refreshToken->addColumn('used_at', 'datetime_immutable', ['notnull' => false]);
        $refreshToken->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
        $refreshToken->addUniqueIndex(['token_hash'], 'uniq_refresh_token_token_hash');
        $refreshToken->addIndex(['user_id'], 'idx_refresh_token_user');
        $refreshToken->addIndex(['family'], 'idx_refresh_token_family');
        $refreshToken->addForeignKeyConstraint('app_user', ['user_id'], ['id'], ['onDelete' => 'CASCADE']);
    }
};
