<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Component\Uid\Uuid;

final class Version20261207165123 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep notifications for the dashboard, add notification channels, and move the weekly overview switch to an email channel';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE notification (id UUID NOT NULL, event VARCHAR(32) NOT NULL, severity VARCHAR(16) NOT NULL, title VARCHAR(255) NOT NULL, body TEXT NOT NULL, facts JSON NOT NULL, link_path VARCHAR(255) DEFAULT NULL, details TEXT DEFAULT NULL, deliveries JSON NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, seen_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, acknowledged_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE INDEX idx_notification_created_at ON notification (created_at)');
        $this->addSql('CREATE INDEX idx_notification_seen_at ON notification (seen_at)');
        $this->addSql('COMMENT ON COLUMN notification.id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN notification.created_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN notification.seen_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN notification.acknowledged_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('CREATE TABLE notification_channel (id UUID NOT NULL, type VARCHAR(16) NOT NULL, name VARCHAR(100) NOT NULL, enabled BOOLEAN DEFAULT true NOT NULL, config TEXT NOT NULL, events JSON NOT NULL, last_sent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, last_error TEXT DEFAULT NULL, last_error_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(id))');
        $this->addSql('COMMENT ON COLUMN notification_channel.id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN notification_channel.last_sent_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN notification_channel.last_error_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN notification_channel.created_at IS \'(DC2Type:datetime_immutable)\'');

        // Email becomes the first channel. It takes the weekly overview as long
        // as the account had it on, and the new alerts from the start.
        $weekly = $this->connection->fetchOne('SELECT CAST(weekly_overview_notification_enabled AS INT) FROM "user" ORDER BY created_at ASC LIMIT 1');
        $events = ['domain_inactive', 'mailbox_failing', 'mailbox_recovered'];
        // No account yet reads as false, and gets the default: on.
        if (false === $weekly || 1 === (int) $weekly) {
            $events[] = 'weekly_overview';
        }
        $this->addSql(
            'INSERT INTO notification_channel (id, type, name, enabled, config, events, created_at) VALUES (:id, \'email\', \'Email\', true, \'\', :events, NOW())',
            ['events' => json_encode($events, JSON_THROW_ON_ERROR), 'id' => Uuid::v7()->toRfc4122()],
        );

        $this->addSql('ALTER TABLE "user" DROP weekly_overview_notification_enabled');
    }

    public function down(Schema $schema): void
    {
        // The switch comes back on only if an enabled email channel still
        // took the weekly overview.
        $this->addSql('ALTER TABLE "user" ADD weekly_overview_notification_enabled BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('UPDATE "user" SET weekly_overview_notification_enabled = EXISTS (SELECT 1 FROM notification_channel WHERE type = \'email\' AND enabled AND events::jsonb @> \'["weekly_overview"]\')');
        $this->addSql('DROP TABLE notification');
        $this->addSql('DROP TABLE notification_channel');
    }
}
