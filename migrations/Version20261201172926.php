<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201172926 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track the checks that find a domain missing from DNS, and when that made it inactive';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE domain ADD missing_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE domain ADD missing_check_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE domain ADD inactive_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('COMMENT ON COLUMN domain.missing_since IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN domain.inactive_since IS \'(DC2Type:datetime_immutable)\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE domain DROP missing_since');
        $this->addSql('ALTER TABLE domain DROP missing_check_count');
        $this->addSql('ALTER TABLE domain DROP inactive_since');
    }
}
