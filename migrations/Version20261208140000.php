<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store SMTP TLS reports and DMARC failure reports, and the metrics switch and token';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE failure_report (id UUID NOT NULL, mailbox_id UUID DEFAULT NULL, received_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, source VARCHAR(16) NOT NULL, message_id VARCHAR(255) NOT NULL, from_address VARCHAR(255) NOT NULL, reported_domain VARCHAR(255) DEFAULT NULL, source_ip VARCHAR(45) DEFAULT NULL, auth_failure VARCHAR(64) DEFAULT NULL, delivery_result VARCHAR(64) DEFAULT NULL, arrival_date TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, original_mail_from VARCHAR(255) DEFAULT NULL, original_rcpt_to VARCHAR(255) DEFAULT NULL, original_from VARCHAR(255) DEFAULT NULL, original_subject VARCHAR(255) DEFAULT NULL, user_agent VARCHAR(255) DEFAULT NULL, fields JSON NOT NULL, original_headers TEXT DEFAULT NULL, raw_message TEXT NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE INDEX IDX_6FBAA8CC66EC35CC ON failure_report (mailbox_id)');
        $this->addSql('CREATE INDEX idx_failure_report_received_at ON failure_report (received_at)');
        $this->addSql('CREATE INDEX idx_failure_report_domain ON failure_report (reported_domain)');
        $this->addSql('CREATE UNIQUE INDEX uniq_failure_report_message_id ON failure_report (message_id)');
        $this->addSql('COMMENT ON COLUMN failure_report.id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN failure_report.mailbox_id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN failure_report.received_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN failure_report.arrival_date IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('CREATE TABLE tls_report (id UUID NOT NULL, mailbox_id UUID DEFAULT NULL, api_key_id UUID DEFAULT NULL, organization_name VARCHAR(255) NOT NULL, report_id VARCHAR(255) NOT NULL, contact_info VARCHAR(255) DEFAULT NULL, begin_date TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, end_date TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, successful_sessions BIGINT NOT NULL, failed_sessions BIGINT NOT NULL, raw_json TEXT NOT NULL, received_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, source VARCHAR(16) NOT NULL, from_address VARCHAR(255) NOT NULL, message_id VARCHAR(255) NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE INDEX IDX_24D0E62E66EC35CC ON tls_report (mailbox_id)');
        $this->addSql('CREATE INDEX IDX_24D0E62E8BE312B3 ON tls_report (api_key_id)');
        $this->addSql('CREATE INDEX idx_tls_report_received_at ON tls_report (received_at)');
        $this->addSql('CREATE UNIQUE INDEX uniq_tls_report_origin ON tls_report (organization_name, report_id)');
        $this->addSql('COMMENT ON COLUMN tls_report.id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN tls_report.mailbox_id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN tls_report.api_key_id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN tls_report.begin_date IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN tls_report.end_date IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN tls_report.received_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('CREATE TABLE tls_report_policy (id UUID NOT NULL, report_id UUID NOT NULL, policy_type VARCHAR(32) NOT NULL, policy_domain VARCHAR(255) NOT NULL, policy_strings JSON NOT NULL, mx_hosts JSON NOT NULL, successful_sessions BIGINT NOT NULL, failed_sessions BIGINT NOT NULL, failure_details JSON NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE INDEX IDX_F0741FFB4BD2A4C0 ON tls_report_policy (report_id)');
        $this->addSql('CREATE INDEX idx_tls_report_policy_domain ON tls_report_policy (policy_domain)');
        $this->addSql('COMMENT ON COLUMN tls_report_policy.id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN tls_report_policy.report_id IS \'(DC2Type:uuid)\'');
        $this->addSql('ALTER TABLE failure_report ADD CONSTRAINT FK_6FBAA8CC66EC35CC FOREIGN KEY (mailbox_id) REFERENCES mailbox (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE tls_report ADD CONSTRAINT FK_24D0E62E66EC35CC FOREIGN KEY (mailbox_id) REFERENCES mailbox (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE tls_report ADD CONSTRAINT FK_24D0E62E8BE312B3 FOREIGN KEY (api_key_id) REFERENCES api_intake_key (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE tls_report_policy ADD CONSTRAINT FK_F0741FFB4BD2A4C0 FOREIGN KEY (report_id) REFERENCES tls_report (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE platform_settings ADD metrics_enabled BOOLEAN DEFAULT NULL');
        $this->addSql('ALTER TABLE platform_settings ADD metrics_token_hash VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE failure_report DROP CONSTRAINT FK_6FBAA8CC66EC35CC');
        $this->addSql('ALTER TABLE tls_report DROP CONSTRAINT FK_24D0E62E66EC35CC');
        $this->addSql('ALTER TABLE tls_report DROP CONSTRAINT FK_24D0E62E8BE312B3');
        $this->addSql('ALTER TABLE tls_report_policy DROP CONSTRAINT FK_F0741FFB4BD2A4C0');
        $this->addSql('DROP TABLE failure_report');
        $this->addSql('DROP TABLE tls_report');
        $this->addSql('DROP TABLE tls_report_policy');
        $this->addSql('ALTER TABLE platform_settings DROP metrics_enabled');
        $this->addSql('ALTER TABLE platform_settings DROP metrics_token_hash');
    }
}
