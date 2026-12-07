<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207202254 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Name each sign-in, so that only an older one can confirm a notification another raised';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notification ADD raised_by_session VARCHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE refresh_tokens ADD sign_in_session VARCHAR(36) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notification DROP raised_by_session');
        $this->addSql('ALTER TABLE refresh_tokens DROP sign_in_session');
    }
}
