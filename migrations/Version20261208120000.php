<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep each report record source\'s reverse DNS name, whether it is confirmed, and its sending service';
    }

    public function up(Schema $schema): void
    {
        // Records stored before this have no name; the reports that arrive
        // from here on bring one.
        $this->addSql('ALTER TABLE report_record ADD source_ip_info_hostname VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE report_record ADD source_ip_info_hostname_verified BOOLEAN DEFAULT false');
        $this->addSql('ALTER TABLE report_record ADD source_ip_info_service VARCHAR(100) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE report_record DROP source_ip_info_hostname');
        $this->addSql('ALTER TABLE report_record DROP source_ip_info_hostname_verified');
        $this->addSql('ALTER TABLE report_record DROP source_ip_info_service');
    }
}
