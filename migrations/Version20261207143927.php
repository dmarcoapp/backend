<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207143927 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the tokens AI assistants sign in to the MCP endpoint with, and the switch for that endpoint';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE mcp_access_token (id UUID NOT NULL, name VARCHAR(100) NOT NULL, lookup_id VARCHAR(16) NOT NULL, secret_hash VARCHAR(64) NOT NULL, scope VARCHAR(16) DEFAULT \'read\' NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, last_used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_mcp_access_token_lookup ON mcp_access_token (lookup_id)');
        $this->addSql('COMMENT ON COLUMN mcp_access_token.id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN mcp_access_token.created_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN mcp_access_token.last_used_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('ALTER TABLE platform_settings ADD mcp_enabled BOOLEAN DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE mcp_access_token');
        $this->addSql('ALTER TABLE platform_settings DROP mcp_enabled');
    }
}
