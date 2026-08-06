<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260806122832 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE locale (code VARCHAR(12) NOT NULL, "default" BOOLEAN NOT NULL, parent_code VARCHAR(12) DEFAULT NULL, PRIMARY KEY (code))');
        $this->addSql('CREATE INDEX IDX_4180C6984AF6062C ON locale (parent_code)');
        $this->addSql('ALTER TABLE locale ADD CONSTRAINT FK_4180C6984AF6062C FOREIGN KEY (parent_code) REFERENCES locale (code) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE locale DROP CONSTRAINT FK_4180C6984AF6062C');
        $this->addSql('DROP TABLE locale');
    }
}
