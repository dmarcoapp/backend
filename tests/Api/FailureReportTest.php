<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\DMARC\FailureReport;
use App\Entity\User\BlocklistEntry;
use App\Enum\Email\ReportSource;
use App\Enum\User\BlocklistEntryKind;
use App\Service\DMARC\FailureReportExporter;
use App\Service\DMARC\FailureReportIngestor;
use App\Service\DMARC\FailureReportReader;
use App\Service\Intake\IngestOutcome;
use DirectoryTree\ImapEngine\FileMessage;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 *
 * @coversNothing
 */
final class FailureReportTest extends ApiIntegrationTestCase
{
    private const string PASSWORD = 'Str0ngPassw0rd!@#';

    protected function setUp(): void
    {
        parent::setUp();

        $this->removeReportData();
        $this->entityManager->createQuery('DELETE FROM '.BlocklistEntry::class)->execute();
    }

    public function testStoresAReportWholeAndOnce(): void
    {
        $message = self::report('one', 'example.com');

        self::assertSame(IngestOutcome::ACCEPTED, $this->ingest($message));
        self::assertSame(IngestOutcome::ALREADY_RECEIVED, $this->ingest($message));

        $this->entityManager->clear();
        $reports = $this->entityManager->getRepository(FailureReport::class)->findAll();
        self::assertCount(1, $reports);
        self::assertSame('one@receiver.example', $reports[0]->getMessageId());
        self::assertSame('reports@receiver.example', $reports[0]->getFromAddress());
        self::assertSame('example.com', $reports[0]->getReportedDomain());
        self::assertSame(ReportSource::MAILBOX, $reports[0]->getSource());
        // The message that failed is kept, body and all.
        self::assertStringContainsString('Please pay the invoice.', $reports[0]->getRawMessage());
    }

    public function testTheBlocklistApplies(): void
    {
        $this->entityManager->persist(new BlocklistEntry('blocked.example', BlocklistEntryKind::DOMAIN));
        $this->entityManager->persist(new BlocklistEntry('spam@receiver.example', BlocklistEntryKind::SENDER));
        $this->entityManager->flush();

        self::assertSame(IngestOutcome::BLOCKED, $this->ingest(self::report('domain', 'blocked.example')));
        self::assertSame(IngestOutcome::BLOCKED, $this->ingest(self::report('sender', 'example.com', 'spam@receiver.example')));
        self::assertSame([], $this->entityManager->getRepository(FailureReport::class)->findAll());
    }

    public function testListsShowsDownloadsAndDeletesReports(): void
    {
        $this->createAccount('ruf@example.com', self::PASSWORD);
        $this->ingest(self::report('a', 'example.com'));
        $this->ingest(self::report('b', 'other.example'));
        $token = $this->login('ruf@example.com', self::PASSWORD);

        $list = $this->requestJson('GET', '/v1/dmarc/failure-reports?filter[eq:reportedDomain]=example.com', headers: $this->authorizeHeaders($token));
        self::assertSame(200, $list->getStatusCode(), (string) $list->getContent());
        $payload = json_decode((string) $list->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $payload['meta']['totalCount']);
        $item = $payload['items'][0];
        self::assertSame('192.0.2.25', $item['sourceIp']);
        self::assertSame('dmarc', $item['authFailure']);
        self::assertSame('Invoice overdue', $item['originalSubject']);
        self::assertNull($item['fields']);
        self::assertNull($item['originalHeaders']);

        $single = json_decode((string) $this->requestJson('GET', '/v1/dmarc/failure-reports/'.$item['id'], headers: $this->authorizeHeaders($token))->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['auth-failure'], $single['fields']['feedback-type']);
        self::assertStringContainsString('Subject: Invoice overdue', $single['originalHeaders']);

        $raw = $this->requestJson('GET', '/v1/dmarc/failure-reports/'.$item['id'].'/raw', headers: $this->authorizeHeaders($token));
        self::assertSame('message/rfc822', $raw->headers->get('Content-Type'));
        self::assertStringStartsWith('attachment;', (string) $raw->headers->get('Content-Disposition'));
        self::assertStringContainsString('Please pay the invoice.', (string) $raw->getContent());

        self::assertSame(200, $this->requestJson('DELETE', '/v1/dmarc/failure-reports/'.$item['id'], headers: $this->authorizeHeaders($token))->getStatusCode());
        self::assertSame(404, $this->requestJson('GET', '/v1/dmarc/failure-reports/'.$item['id'], headers: $this->authorizeHeaders($token))->getStatusCode());
    }

    public function testExportsTheReportsTheFiltersSelect(): void
    {
        $this->createAccount('ruf-export@example.com', self::PASSWORD);
        $this->ingest(self::report('a', 'example.com'));
        $this->ingest(self::report('b', 'other.example'));
        $token = $this->login('ruf-export@example.com', self::PASSWORD);

        $csv = $this->requestJson('GET', '/v1/dmarc/failure-reports/export?format=csv&filter[eq:reportedDomain]=other.example', headers: $this->authorizeHeaders($token));
        self::assertSame(200, $csv->getStatusCode());
        self::assertStringStartsWith('attachment; filename=failure-reports-', (string) $csv->headers->get('Content-Disposition'));
        $lines = explode("\n", trim($this->content($csv)));
        self::assertSame(implode(',', FailureReportExporter::COLUMNS), $lines[0]);
        self::assertCount(2, $lines);
        self::assertStringContainsString(',other.example,dmarc,192.0.2.25,', $lines[1]);

        $json = $this->requestJson('GET', '/v1/dmarc/failure-reports/export?format=json', headers: $this->authorizeHeaders($token));
        $rows = json_decode($this->content($json), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['example.com', 'other.example'], array_column($rows, 'reportedDomain'));
        self::assertSame('Invoice overdue', $rows[0]['originalSubject']);
        self::assertSame('reports@receiver.example', $rows[0]['reportedBy']);
        self::assertArrayNotHasKey('originalHeaders', $rows[0]);
    }

    public function testNeedsSigningIn(): void
    {
        self::assertSame(401, $this->requestJson('GET', '/v1/dmarc/failure-reports')->getStatusCode());
    }

    private function content(Response $response): string
    {
        ob_start();

        try {
            $response->sendContent();
        } finally {
            $content = (string) ob_get_clean();
        }

        return $content;
    }

    private function ingest(string $message): IngestOutcome
    {
        $data = FailureReportReader::find(new FileMessage($message));
        self::assertNotNull($data);

        return self::getContainer()->get(FailureReportIngestor::class)->ingest($data, ReportSource::MAILBOX);
    }

    private static function report(string $id, string $domain, string $from = 'reports@receiver.example'): string
    {
        return <<<EML
From: {$from}
To: ruf@{$domain}
Subject: Failure report
Message-ID: <{$id}@receiver.example>
MIME-Version: 1.0
Content-Type: multipart/report; report-type=feedback-report; boundary="r1"

--r1
Content-Type: text/plain

A message failed DMARC.
--r1
Content-Type: message/feedback-report

Feedback-Type: auth-failure
User-Agent: Lua/1.0
Version: 1
Source-IP: 192.0.2.25
Reported-Domain: {$domain}
Auth-Failure: dmarc

--r1
Content-Type: message/rfc822

From: ceo@{$domain}
Subject: Invoice overdue

Please pay the invoice.
--r1--
EML;
    }
}
