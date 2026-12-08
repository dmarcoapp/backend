<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the RFC 9990 policy and report fields, the envelope recipient, and the human-readable results';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE report ADD testing_policy VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE report ADD discovery_method VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE report ADD fo_policy VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE report ADD generator VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE report ADD report_errors JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE report_record ADD envelope_to VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE report_record ADD human_results JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE report DROP testing_policy');
        $this->addSql('ALTER TABLE report DROP discovery_method');
        $this->addSql('ALTER TABLE report DROP fo_policy');
        $this->addSql('ALTER TABLE report DROP generator');
        $this->addSql('ALTER TABLE report DROP report_errors');
        $this->addSql('ALTER TABLE report_record DROP envelope_to');
        $this->addSql('ALTER TABLE report_record DROP human_results');
    }
}
