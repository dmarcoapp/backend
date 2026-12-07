<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Recount each report\'s DMARC, SPF and DKIM compliance as the share of messages aligned';
    }

    public function up(Schema $schema): void
    {
        // Earlier versions counted rows instead of messages, took a "none"
        // disposition for a DMARC pass (every message is "none" under
        // p=none) and mixed SPF and DKIM results into the alignment shares.
        $this->addSql(<<<'SQL'
            UPDATE report SET
                dmarc_compliance = CASE WHEN totals.messages > 0 THEN CAST(totals.dmarc AS DOUBLE PRECISION) / totals.messages END,
                dkim_compliance = CASE WHEN totals.messages > 0 THEN CAST(totals.dkim AS DOUBLE PRECISION) / totals.messages END,
                spf_compliance = CASE WHEN totals.messages > 0 THEN CAST(totals.spf AS DOUBLE PRECISION) / totals.messages END
            FROM (
                SELECT
                    report_id,
                    SUM(count) AS messages,
                    SUM(CASE WHEN dkim_align = 'pass' OR spf_align = 'pass' THEN count ELSE 0 END) AS dmarc,
                    SUM(CASE WHEN dkim_align = 'pass' THEN count ELSE 0 END) AS dkim,
                    SUM(CASE WHEN spf_align = 'pass' THEN count ELSE 0 END) AS spf
                FROM report_record
                GROUP BY report_id
            ) AS totals
            WHERE report.id = totals.report_id AND report.is_processed = true
            SQL);
    }

    public function down(Schema $schema): void
    {
        // The old shares were wrong; there is nothing to go back to.
    }
}
