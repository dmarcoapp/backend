<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep each report record\'s From and envelope From domains, and why the receiver overrode the policy';
    }

    public function up(Schema $schema): void
    {
        // Records stored before this have none of the three; their reports'
        // XML is kept, but nothing reads it again.
        $this->addSql('ALTER TABLE report_record ADD header_from VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE report_record ADD envelope_from VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE report_record ADD override_reasons JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE report_record DROP header_from');
        $this->addSql('ALTER TABLE report_record DROP envelope_from');
        $this->addSql('ALTER TABLE report_record DROP override_reasons');
    }
}
