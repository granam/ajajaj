<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260814141837 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the variant availability flag';
    }

    public function up(Schema $schema): void
    {
        // NOT NULL DEFAULT true: existing variants predate the flag and were all sellable,
        // so backfilling them to false would empty the catalogue on deploy.
        $this->addSql('ALTER TABLE product_variant ADD available BOOLEAN DEFAULT true NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE product_variant DROP available');
    }
}
