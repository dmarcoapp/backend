<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Controller\DMARC\RecordExportController;
use App\Entity\DMARC\IpInfo;
use App\Entity\DMARC\Report;
use App\Entity\DMARC\ReportRecord;
use App\Entity\Email\Email;
use App\Enum\DMARC\DispositionType;
use App\Enum\DMARC\DKIMAlign;
use App\Enum\DMARC\SPFAlign;
use App\Enum\DMARC\SPFResult;
use App\Service\DMARC\RecordExporter;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[CoversClass(RecordExportController::class)]
#[CoversClass(RecordExporter::class)]
final class RecordExportTest extends ApiIntegrationTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->removeReportData();
        $this->removeAccounts();
        $this->createAccount('owner@example.com', 'Str0ngPassw0rd!@#');
        $this->token = $this->login('owner@example.com', 'Str0ngPassw0rd!@#');
    }

    public function testExportsTheRecordsOfTheFilteredReportsAsCsv(): void
    {
        $this->storeReport('example.com', 'first', '2024-01-02', ['192.0.2.1' => '=HYPERLINK("x")', '192.0.2.2' => 'example.com']);
        $this->storeReport('example.org', 'other', '2024-01-01', ['198.51.100.1' => 'example.org']);

        $response = $this->requestJson('GET', '/v1/dmarc/records/export?format=csv&filter[eq:domain]=example.com', headers: $this->authorizeHeaders($this->token));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment; filename=dmarc-records-', (string) $response->headers->get('Content-Disposition'));

        $lines = array_map(static fn (string $line): array => str_getcsv($line, escape: ''), array_filter(explode("\n", $this->content($response))));
        self::assertSame(RecordExporter::COLUMNS, $lines[0]);
        self::assertCount(3, $lines);
        $row = array_combine(RecordExporter::COLUMNS, $lines[1]);
        self::assertSame('first', $row['reportId']);
        self::assertSame('2024-01-02T00:00:00Z', $row['beginDate']);
        self::assertSame('192.0.2.1', $row['sourceIp']);
        self::assertSame('Example Net', $row['sourceName']);
        self::assertSame('true', $row['hostnameVerified']);
        self::assertSame('quarantine', $row['disposition']);
        self::assertSame('forwarded: list', $row['overrideReasons']);
        // A spreadsheet would run it as a formula.
        self::assertSame('\'=HYPERLINK("x")', $row['headerFrom']);
    }

    public function testExportsJsonInTheOrderReportsBegan(): void
    {
        $this->storeReport('example.com', 'later', '2024-01-03', ['192.0.2.1' => 'example.com']);
        $this->storeReport('example.com', 'earlier', '2024-01-01', ['192.0.2.2' => 'example.com']);

        $response = $this->requestJson('GET', '/v1/dmarc/records/export?format=json', headers: $this->authorizeHeaders($this->token));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $rows = json_decode($this->content($response), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['earlier', 'later'], array_column($rows, 'reportId'));
        self::assertSame(3, $rows[0]['count']);
        self::assertTrue($rows[0]['hostnameVerified']);
        self::assertSame([['type' => 'forwarded', 'comment' => 'list']], $rows[0]['overrideReasons']);
    }

    public function testReadsReportsInChunksWithoutLosingTheFilter(): void
    {
        $this->storeReport('example.com', 'a', '2024-01-01', ['192.0.2.1' => 'example.com']);
        $this->storeReport('example.org', 'b', '2024-01-02', ['192.0.2.2' => 'example.org']);
        $this->storeReport('example.com', 'c', '2024-01-02', ['192.0.2.3' => 'example.com']);
        $this->storeReport('example.com', 'd', '2024-01-03', ['192.0.2.4' => 'example.com']);
        $this->storeReport('example.org', 'e', '2024-01-04', ['192.0.2.5' => 'example.org']);

        $repository = self::getContainer()->get(\App\Repository\DMARC\ReportRepository::class);
        $chunks = iterator_to_array($repository->iterateFilteredReportIds(
            new \App\DTO\Input\Common\Pagination(filter: ['eq:domain' => 'example.com']),
            chunkSize: 1,
        ), false);

        self::assertCount(3, $chunks);
        $exported = array_column(iterator_to_array(self::getContainer()->get(RecordExporter::class)->rows(
            new \App\DTO\Input\Common\Pagination(filter: ['eq:domain' => 'example.com']),
        ), false), 'reportId');
        self::assertSame(['a', 'c', 'd'], $exported);
    }

    public function testExportsAnEmptyListWhenNothingMatches(): void
    {
        $response = $this->requestJson('GET', '/v1/dmarc/records/export?format=json', headers: $this->authorizeHeaders($this->token));

        self::assertSame([], json_decode($this->content($response), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testRefusesAnUnknownFormat(): void
    {
        $response = $this->requestJson('GET', '/v1/dmarc/records/export?format=xlsx', headers: $this->authorizeHeaders($this->token));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testNeedsASignIn(): void
    {
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->requestJson('GET', '/v1/dmarc/records/export')->getStatusCode());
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

    /**
     * @param array<string, string> $records header From by source address
     */
    private function storeReport(string $domain, string $reportId, string $begin, array $records): void
    {
        $utc = new \DateTimeZone('UTC');
        $email = new Email()
            ->setCreatedAt(new \DateTimeImmutable($begin, $utc))
            ->setFromAddress('reporter@example.net')
            ->setToAddress('inbound@example.com')
            ->setMessageId('<'.$reportId.'@example.net>')
            ->setAttachmentFilename('report.xml')
            ->setAttachmentContentType('application/xml')
        ;
        $report = new Report()
            ->setEmail($email)
            ->setRawXML('<xml/>')
            ->setIsProcessed(true)
            ->setReportingOrganization('Reporter')
            ->setReportId($reportId)
            ->setBeginDate(new \DateTimeImmutable($begin, $utc))
            ->setEndDate(new \DateTimeImmutable($begin.' 23:59:59', $utc))
            ->setDomain($domain)
            ->setSumCount(3 * count($records))
        ;
        foreach ($records as $sourceIp => $headerFrom) {
            $record = new ReportRecord()
                ->setReport($report)
                ->setSourceIp($sourceIp)
                ->setSourceIpInfo(new IpInfo()->setOrgName('Example Net')->setHostname('mx.example.net')->setHostnameVerified(true))
                ->setCount(3)
                ->setDisposition(DispositionType::QUARANTINE)
                ->setDkimAlign(DKIMAlign::FAIL)
                ->setSpfAlign(SPFAlign::FAIL)
                ->setDkimAuth('fail')
                ->setDkimDomain($domain)
                ->setSpfAuth(SPFResult::FAIL)
                ->setSpfDomain($domain)
                ->setHeaderFrom($headerFrom)
                ->setOverrideReasons([['type' => 'forwarded', 'comment' => 'list']])
            ;
            $report->addRecord($record);
            $this->entityManager->persist($record);
        }
        $this->entityManager->persist($email);
        $this->entityManager->persist($report);
        $this->entityManager->flush();
    }
}
