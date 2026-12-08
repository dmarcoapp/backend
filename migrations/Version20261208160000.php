<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Account security notifications only inform, so none waits for a confirmation any more';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notification DROP acknowledged_at');
        $this->addSql('ALTER TABLE notification DROP raised_by_session');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notification ADD acknowledged_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE notification ADD raised_by_session VARCHAR(36) DEFAULT NULL');
        $this->addSql('COMMENT ON COLUMN notification.acknowledged_at IS \'(DC2Type:datetime_immutable)\'');
    }
}
