<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207150036 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the apps that connect to the MCP endpoint with OAuth, their codes, and their tokens';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE oauth_authorization_code (id UUID NOT NULL, client_id UUID NOT NULL, code_hash VARCHAR(64) NOT NULL, redirect_uri TEXT NOT NULL, code_challenge VARCHAR(128) NOT NULL, scope VARCHAR(16) NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE INDEX IDX_793B081719EB6921 ON oauth_authorization_code (client_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_authorization_code_hash ON oauth_authorization_code (code_hash)');
        $this->addSql('COMMENT ON COLUMN oauth_authorization_code.id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN oauth_authorization_code.client_id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN oauth_authorization_code.expires_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('CREATE TABLE oauth_client (id UUID NOT NULL, client_id VARCHAR(64) NOT NULL, name VARCHAR(100) NOT NULL, redirect_uris JSON NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_client_client_id ON oauth_client (client_id)');
        $this->addSql('COMMENT ON COLUMN oauth_client.id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN oauth_client.created_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('CREATE TABLE oauth_grant (id UUID NOT NULL, client_id UUID NOT NULL, scope VARCHAR(16) NOT NULL, access_token_hash VARCHAR(64) NOT NULL, access_token_expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, refresh_token_hash VARCHAR(64) NOT NULL, refresh_token_expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, previous_refresh_token_hash VARCHAR(64) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, last_used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY(id))');
        $this->addSql('CREATE INDEX IDX_4E068C5D19EB6921 ON oauth_grant (client_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_grant_access_token ON oauth_grant (access_token_hash)');
        $this->addSql('CREATE UNIQUE INDEX uniq_oauth_grant_refresh_token ON oauth_grant (refresh_token_hash)');
        $this->addSql('CREATE INDEX idx_oauth_grant_previous_refresh_token ON oauth_grant (previous_refresh_token_hash)');
        $this->addSql('COMMENT ON COLUMN oauth_grant.id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN oauth_grant.client_id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN oauth_grant.access_token_expires_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN oauth_grant.refresh_token_expires_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN oauth_grant.created_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN oauth_grant.last_used_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('ALTER TABLE oauth_authorization_code ADD CONSTRAINT FK_793B081719EB6921 FOREIGN KEY (client_id) REFERENCES oauth_client (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE oauth_grant ADD CONSTRAINT FK_4E068C5D19EB6921 FOREIGN KEY (client_id) REFERENCES oauth_client (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE oauth_authorization_code DROP CONSTRAINT FK_793B081719EB6921');
        $this->addSql('ALTER TABLE oauth_grant DROP CONSTRAINT FK_4E068C5D19EB6921');
        $this->addSql('DROP TABLE oauth_authorization_code');
        $this->addSql('DROP TABLE oauth_client');
        $this->addSql('DROP TABLE oauth_grant');
    }
}
