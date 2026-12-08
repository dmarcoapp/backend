<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark the reports read from XML that is not well-formed';
    }

    public function up(Schema $schema): void
    {
        // Reports stored before this are taken as whole: which of them were
        // read with the parser's recovery was not kept.
        $this->addSql('ALTER TABLE report ADD recovered BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE report DROP recovered');
    }
}
