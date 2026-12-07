<?php

declare(strict_types=1);

namespace Ajajaj\Api\RateLimit;

use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;

/**
 * Adds the database limiter's table to the schema Doctrine expects. No entity maps it, so
 * `doctrine:schema:validate` would otherwise offer to drop it, as with the code sequences.
 */
readonly class DoctrineRateLimitSchemaListener
{
    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $schema = $event->getSchema();

        if ($schema->hasTable(DoctrineRateLimiter::TABLE)) {
            return;
        }

        $table = $schema->createTable(DoctrineRateLimiter::TABLE);
        $table->addColumn('subject', Types::STRING, ['length' => 255]);
        $table->addColumn('theoretical_arrival', Types::BIGINT);
        $table->addPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('subject')->create());
    }
}
