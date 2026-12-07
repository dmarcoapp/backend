<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Write the domains of stored reports and domains in lower case';
    }

    public function up(Schema $schema): void
    {
        // Reports name their domain in lower case from now on. A domain or a
        // report whose lower-case spelling is already taken keeps its own, so
        // no unique key is broken; lookups ignore case either way.
        $this->addSql(<<<'SQL'
            UPDATE domain SET domain = LOWER(domain)
            WHERE domain <> LOWER(domain)
              AND NOT EXISTS (SELECT 1 FROM domain other WHERE other.domain = LOWER(domain.domain))
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE report SET domain = LOWER(domain)
            WHERE domain <> LOWER(domain)
              AND NOT EXISTS (
                  SELECT 1 FROM report other
                  WHERE other.domain = LOWER(report.domain)
                    AND other.reporting_organization = report.reporting_organization
                    AND other.report_id = report.report_id
                    AND other.begin_date = report.begin_date
              )
            SQL);
    }

    public function down(Schema $schema): void
    {
        // The original spelling is not kept; lower case reads the same.
    }
}
