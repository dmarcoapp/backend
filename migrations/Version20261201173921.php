<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201173921 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Say of every blocklist entry whether it blocks a sender or a domain';
    }

    public function up(Schema $schema): void
    {
        // Until now an entry without an "@" could only be a domain.
        $this->addSql("ALTER TABLE email_blocklist_entry ADD kind VARCHAR(16) DEFAULT 'sender' NOT NULL");
        $this->addSql("UPDATE email_blocklist_entry SET kind = 'domain' WHERE pattern NOT LIKE '%@%'");
        $this->addSql('ALTER TABLE email_blocklist_entry ALTER kind DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE email_blocklist_entry DROP kind');
    }
}
