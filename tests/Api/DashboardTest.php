<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\DMARC\Domain;
use App\Entity\DMARC\FailureReport;
use App\Entity\DMARC\IpInfo;
use App\Entity\DMARC\Report;
use App\Entity\DMARC\ReportRecord;
use App\Entity\Email\Email;
use App\Entity\TLS\TlsReport;
use App\Entity\TLS\TlsReportPolicy;
use App\Enum\DMARC\DispositionType;
use App\Enum\DMARC\DKIMAlign;
use App\Enum\DMARC\SPFAlign;
use App\Enum\DMARC\SPFResult;
use App\Enum\Email\ReportSource;

/**
 * @internal
 *
 * @coversNothing
 */
final class DashboardTest extends ApiIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->removeReportData();
    }

    public function testDashboardReturnsMetricsAndCaches(): void
    {
        $this->createAccount('dash@example.com', 'Str0ngPassw0rd!@#');

        $domain = new Domain('example.com');
        $domain->setLastChecked(new \DateTimeImmutable());
        $this->entityManager->persist($domain);

        $email = new Email();
        $email
            ->setCreatedAt(new \DateTimeImmutable('-1 day'))
            ->setFromAddress('reporter@example.com')
            ->setToAddress('inbound@example.com')
            ->setMessageId('<message@example.com>')
            ->setAttachmentFilename('report.xml')
            ->setAttachmentContentType('application/xml')
        ;

        $report = new Report();
        $report
            ->setEmail($email)
            ->setRawXML('<xml/>')
            ->setIsProcessed(true)
            ->setBeginDate(new \DateTimeImmutable('-2 days'))
            ->setEndDate(new \DateTimeImmutable('-1 day'))
            ->setDomain('example.com')
            ->setSumCount(5)
            ->setDmarcCompliance(1.0)
            ->setSpfCompliance(1.0)
            ->setDkimCompliance(1.0)
        ;

        $email->setReport($report);

        $this->entityManager->persist($email);
        $this->entityManager->persist($report);
        $this->entityManager->flush();

        $token = $this->login('dash@example.com', 'Str0ngPassw0rd!@#');

        $firstResponse = $this->requestJson(
            method: 'GET',
            uri: '/v1/dashboard?periodDays=7',
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $firstResponse->getStatusCode());
        $firstPayload = json_decode((string) $firstResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $firstPayload['reportCount'] ?? null);
        self::assertSame(5, $firstPayload['messageCount'] ?? null);

        foreach (['reportCount', 'messageCount', 'passRate', 'compliance', 'newDomainCount', 'threatCountByDate', 'topOffenders', 'topSenders', 'sourceCountryDistribution', 'topReportingOrganizations'] as $key) {
            self::assertArrayHasKey($key, $firstPayload);
        }

        // JSON writes a trend of 0.0 as 0.
        self::assertEquals(['aggregate' => ['count' => 1, 'trend' => 0], 'tls' => ['count' => 0, 'trend' => 0], 'failure' => ['count' => 0, 'trend' => 0]], $firstPayload['reports']);
        self::assertSame(0, $firstPayload['failedDeliveredCount']);
        self::assertCount(7, $firstPayload['failedDeliveredCountByDate']);
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        self::assertSame([
            'start' => $today->modify('-7 days')->format('Y-m-d'),
            'end' => $today->modify('-1 day')->format('Y-m-d'),
            'previousStart' => $today->modify('-14 days')->format('Y-m-d'),
            'previousEnd' => $today->modify('-8 days')->format('Y-m-d'),
            'comparable' => true,
        ], $firstPayload['period']);
        self::assertSame(['domains' => [], 'findings' => []], $firstPayload['attention']);
        self::assertSame([], $firstPayload['domains'], 'The report has no records, so no traffic.');
        self::assertNotNull($firstPayload['intake']['lastReceived']['aggregate']);
        self::assertNull($firstPayload['intake']['lastReceived']['tls']);
        self::assertSame([], $firstPayload['intake']['mailboxes']);

        $secondResponse = $this->requestJson(
            method: 'GET',
            uri: '/v1/dashboard?periodDays=7',
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $secondResponse->getStatusCode());
        self::assertSame((string) $firstResponse->getContent(), (string) $secondResponse->getContent());
    }

    public function testDashboardRejectsInvalidPeriod(): void
    {
        $this->createAccount('dash2@example.com', 'Str0ngPassw0rd!@#');

        $token = $this->login('dash2@example.com', 'Str0ngPassw0rd!@#');

        $response = $this->requestJson(
            method: 'GET',
            uri: '/v1/dashboard?periodDays=5',
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(422, $response->getStatusCode());
    }

    public function testDashboardCountsNothingWithoutReports(): void
    {
        $this->createAccount('dash3@example.com', 'Str0ngPassw0rd!@#');

        $token = $this->login('dash3@example.com', 'Str0ngPassw0rd!@#');

        $response = $this->requestJson(
            method: 'GET',
            uri: '/v1/dashboard?periodDays=7',
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(0, $payload['reportCount'] ?? null);
        self::assertSame(0, $payload['messageCount'] ?? null);
    }

    public function testDashboardKeepsAnsweringOnItsOldPath(): void
    {
        $this->createAccount('dash4@example.com', 'Str0ngPassw0rd!@#');

        $token = $this->login('dash4@example.com', 'Str0ngPassw0rd!@#');

        $response = $this->requestJson(
            method: 'GET',
            uri: '/v1/user/dashboard?periodDays=7',
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testDashboardThreatCountByDateCountsQuarantineAndReject(): void
    {
        $this->createAccount('dash5@example.com', 'Str0ngPassw0rd!@#');

        $domain = new Domain('example.com');
        $domain->setLastChecked(new \DateTimeImmutable());
        $this->entityManager->persist($domain);

        $email = new Email();
        $email
            ->setCreatedAt(new \DateTimeImmutable('-1 day'))
            ->setFromAddress('reporter@example.com')
            ->setToAddress('inbound@example.com')
            ->setMessageId('<message@example.com>')
            ->setAttachmentFilename('report.xml')
            ->setAttachmentContentType('application/xml')
        ;

        $beginDate = new \DateTimeImmutable('-2 days');
        $report = new Report();
        $report
            ->setEmail($email)
            ->setRawXML('<xml/>')
            ->setIsProcessed(true)
            ->setBeginDate($beginDate)
            ->setEndDate(new \DateTimeImmutable('-1 day'))
            ->setDomain('example.com')
            ->setSumCount(10)
            ->setDmarcCompliance(1.0)
            ->setSpfCompliance(1.0)
            ->setDkimCompliance(1.0)
        ;

        $report->addRecord($this->createReportRecord($report, 3, DispositionType::QUARANTINE));
        $report->addRecord($this->createReportRecord($report, 2, DispositionType::REJECT));
        $report->addRecord($this->createReportRecord($report, 5, DispositionType::NONE));

        $email->setReport($report);

        $this->entityManager->persist($email);
        $this->entityManager->persist($report);
        $this->entityManager->flush();

        $token = $this->login('dash5@example.com', 'Str0ngPassw0rd!@#');

        $response = $this->requestJson(
            method: 'GET',
            uri: '/v1/dashboard?periodDays=7',
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $key = $beginDate->format('Y-m-d');
        self::assertSame(5, $payload['threatCountByDate'][$key] ?? null);
    }

    public function testDashboardTopMetricsContainExpectedValues(): void
    {
        $this->createAccount('dash6@example.com', 'Str0ngPassw0rd!@#');

        $domain = new Domain('example.com');
        $domain->setLastChecked(new \DateTimeImmutable());
        $this->entityManager->persist($domain);

        $email = new Email();
        $email
            ->setCreatedAt(new \DateTimeImmutable('-1 day'))
            ->setFromAddress('reporter@example.com')
            ->setToAddress('inbound@example.com')
            ->setMessageId('<message@example.com>')
            ->setAttachmentFilename('report.xml')
            ->setAttachmentContentType('application/xml')
        ;

        $report = new Report();
        $report
            ->setEmail($email)
            ->setRawXML('<xml/>')
            ->setIsProcessed(true)
            ->setBeginDate(new \DateTimeImmutable('-2 days'))
            ->setEndDate(new \DateTimeImmutable('-1 day'))
            ->setDomain('example.com')
            ->setReportingOrganization('Example Reporter')
            ->setSumCount(10)
            ->setDmarcCompliance(1.0)
            ->setSpfCompliance(1.0)
            ->setDkimCompliance(1.0)
        ;

        $ipInfo = (new IpInfo())
            ->setOrgAbuseEmail('abuse@example.net')
            ->setOrgCountry('HU')
            ->setOrgName('Example Org')
            ->setOrgTechEmail('tech@example.net')
        ;

        $report->addRecord(
            $this->createReportRecord(
                report: $report,
                count: 4,
                disposition: DispositionType::QUARANTINE,
                sourceIp: '198.51.100.10',
                sourceIpInfo: $ipInfo,
                aligned: false,
            )
        );

        // Failed DMARC but delivered, as under p=none: still an offender.
        $report->addRecord(
            $this->createReportRecord(
                report: $report,
                count: 2,
                disposition: DispositionType::NONE,
                sourceIp: '198.51.100.30',
                aligned: false,
            )
        );

        // Blocked although it passed, by the receiver's own choice: not one.
        $report->addRecord(
            $this->createReportRecord(
                report: $report,
                count: 1,
                disposition: DispositionType::REJECT,
                sourceIp: '198.51.100.40',
            )
        );

        $senderIpInfo = (new IpInfo())
            ->setOrgAbuseEmail('sender-abuse@example.net')
            ->setOrgCountry('US')
            ->setOrgName('Sender Org')
            ->setOrgTechEmail('sender-tech@example.net')
        ;

        $report->addRecord(
            $this->createReportRecord(
                report: $report,
                count: 6,
                disposition: DispositionType::NONE,
                sourceIp: '198.51.100.20',
                sourceIpInfo: $senderIpInfo,
            )
        );

        $email->setReport($report);

        $this->entityManager->persist($email);
        $this->entityManager->persist($report);
        $this->entityManager->flush();

        $token = $this->login('dash6@example.com', 'Str0ngPassw0rd!@#');

        $response = $this->requestJson(
            method: 'GET',
            uri: '/v1/dashboard?periodDays=7',
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('198.51.100.10', $payload['topOffenders'][0]['sourceIp'] ?? null);
        self::assertSame(4, $payload['topOffenders'][0]['count'] ?? null);
        self::assertSame('abuse@example.net', $payload['topOffenders'][0]['sourceIpInfo']['orgAbuseEmail'] ?? null);
        self::assertSame('HU', $payload['topOffenders'][0]['sourceIpInfo']['orgCountry'] ?? null);
        self::assertSame('Example Org', $payload['topOffenders'][0]['sourceIpInfo']['orgName'] ?? null);
        self::assertSame('tech@example.net', $payload['topOffenders'][0]['sourceIpInfo']['orgTechEmail'] ?? null);
        self::assertSame(['198.51.100.10', '198.51.100.30'], array_column($payload['topOffenders'], 'sourceIp'));

        self::assertSame('198.51.100.20', $payload['topSenders'][0]['sourceIp'] ?? null);
        self::assertSame(6, $payload['topSenders'][0]['count'] ?? null);
        self::assertSame('sender-abuse@example.net', $payload['topSenders'][0]['sourceIpInfo']['orgAbuseEmail'] ?? null);
        self::assertSame('US', $payload['topSenders'][0]['sourceIpInfo']['orgCountry'] ?? null);
        self::assertSame('Sender Org', $payload['topSenders'][0]['sourceIpInfo']['orgName'] ?? null);
        self::assertSame('sender-tech@example.net', $payload['topSenders'][0]['sourceIpInfo']['orgTechEmail'] ?? null);

        self::assertSame(6, $payload['sourceCountryDistribution'][0]['count'] ?? null);
        self::assertSame('US', $payload['sourceCountryDistribution'][0]['country'] ?? null);
        self::assertSame(4, $payload['sourceCountryDistribution'][1]['count'] ?? null);
        self::assertSame('HU', $payload['sourceCountryDistribution'][1]['country'] ?? null);

        self::assertSame('Example Reporter', $payload['topReportingOrganizations'][0]['reportingOrganization'] ?? null);
        self::assertSame(1, $payload['topReportingOrganizations'][0]['count'] ?? null);

        // Failing mail delivered without a policy that stops it: the domain
        // needs attention, as in the weekly overview.
        self::assertSame(2, $payload['failedDeliveredCount']);
        self::assertSame(['example.com'], $payload['attention']['domains']);
        self::assertSame('delivered_failures', $payload['attention']['findings'][0]['type']);
        self::assertSame((string) $domain->getId(), $payload['attention']['findings'][0]['domainId']);
        self::assertSame(2, $payload['attention']['findings'][0]['delivered']);
        self::assertSame('198.51.100.30', $payload['attention']['findings'][0]['topSource']['ip']);
        self::assertSame('example.com', $payload['domains'][0]['domain']);
        self::assertSame(13, $payload['domains'][0]['messages']);
        self::assertTrue($payload['domains'][0]['needsAttention']);
        self::assertNull($payload['domains'][0]['passRateChangePoints']);
    }

    public function testDashboardOffersNinetyDays(): void
    {
        $this->createAccount('dash7@example.com', 'Str0ngPassw0rd!@#');
        $token = $this->login('dash7@example.com', 'Str0ngPassw0rd!@#');

        $response = $this->requestJson(method: 'GET', uri: '/v1/dashboard?periodDays=90', headers: $this->authorizeHeaders($token));

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(90, $payload['messageCountByDate']);
        // The default retention of a year keeps the 90 days before as well.
        self::assertTrue($payload['period']['comparable']);
    }

    public function testDashboardBreaksDownTlsFailuresAndPolicies(): void
    {
        $this->createAccount('dash8@example.com', 'Str0ngPassw0rd!@#');

        $first = $this->createTlsReport('first');
        // Details cover 7 of the 10 failures; the rest have no result type.
        $this->addTlsPolicy($first, 'sts', 'example.com', 90, 10, [
            ['resultType' => 'certificate-expired', 'failedSessionCount' => 5],
            ['resultType' => 'STARTTLS-not-supported', 'failedSessionCount' => 2],
        ]);
        $this->addTlsPolicy($first, 'no-policy-found', 'example.org', 40, 0, []);
        $this->addTlsPolicy($first, 'no-policy-found', 'example.net', 15, 0, []);
        $second = $this->createTlsReport('second');
        // A second sender found no policy for example.com: it still counts as MTA-STS.
        $this->addTlsPolicy($second, 'no-policy-found', 'example.com', 20, 0, []);
        $this->addTlsPolicy($second, 'tlsa', 'example.info', 30, 3, [
            ['resultType' => 'certificate-expired', 'failedSessionCount' => 3],
        ]);
        // Began before the period: left out.
        $old = $this->createTlsReport('old', new \DateTimeImmutable('-20 days'));
        $this->addTlsPolicy($old, 'no-policy-found', 'old.example', 500, 500, [['resultType' => 'validation-failure', 'failedSessionCount' => 500]]);

        $this->createFailureReport('dkim', '198.51.100.7', 'example.com');
        $this->createFailureReport('dkim', '198.51.100.7', 'example.org');
        $this->createFailureReport('spf', '198.51.100.7', 'example.com');
        $this->createFailureReport('spf', '203.0.113.9', 'example.com');
        $this->createFailureReport(null, null, 'example.com');
        $this->createFailureReport('dkim', '203.0.113.9', 'example.com', new \DateTimeImmutable('-20 days'));

        // An aggregate report of the period names the owner of one of the IPs.
        $email = new Email();
        $email
            ->setCreatedAt(new \DateTimeImmutable('-1 day'))
            ->setFromAddress('reporter@example.com')
            ->setToAddress('inbound@example.com')
            ->setMessageId('<aggregate@example.com>')
            ->setAttachmentFilename('report.xml')
            ->setAttachmentContentType('application/xml')
        ;
        $report = new Report();
        $report
            ->setEmail($email)
            ->setRawXML('<xml/>')
            ->setIsProcessed(true)
            ->setBeginDate(new \DateTimeImmutable('-2 days'))
            ->setEndDate(new \DateTimeImmutable('-1 day'))
            ->setDomain('example.com')
            ->setSumCount(3)
            ->setDmarcCompliance(0.0)
            ->setSpfCompliance(0.0)
            ->setDkimCompliance(0.0)
        ;
        $email->setReport($report);
        $report->addRecord($this->createReportRecord($report, 3, DispositionType::NONE, '198.51.100.7', (new IpInfo())->setOrgName('Spoofer Net')->setOrgCountry('NL'), false));
        $this->entityManager->persist($email);
        $this->entityManager->persist($report);
        $this->entityManager->flush();

        $token = $this->login('dash8@example.com', 'Str0ngPassw0rd!@#');
        $response = $this->requestJson(method: 'GET', uri: '/v1/dashboard?periodDays=7', headers: $this->authorizeHeaders($token));

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame([
            ['resultType' => 'certificate-expired', 'sessions' => 8],
            ['resultType' => null, 'sessions' => 3],
            ['resultType' => 'starttls-not-supported', 'sessions' => 2],
        ], $payload['tls']['failureReasons']);
        self::assertSame([
            'types' => [
                ['policyType' => 'tlsa', 'domains' => 1, 'sessions' => 33],
                ['policyType' => 'sts', 'domains' => 1, 'sessions' => 120],
                ['policyType' => 'no-policy-found', 'domains' => 2, 'sessions' => 55],
            ],
            'withoutPolicy' => [
                ['domain' => 'example.org', 'sessions' => 40],
                ['domain' => 'example.net', 'sessions' => 15],
            ],
            'withoutPolicyCount' => 2,
        ], $payload['tls']['policies']);

        self::assertSame([
            ['authFailure' => 'dkim', 'count' => 2],
            ['authFailure' => 'spf', 'count' => 2],
            ['authFailure' => null, 'count' => 1],
        ], $payload['failureReports']['authFailures']);
        self::assertCount(2, $payload['failureReports']['sources']);
        self::assertSame(['ip' => '198.51.100.7', 'count' => 3, 'domains' => 2, 'orgName' => 'Spoofer Net', 'orgCountry' => 'NL'], array_intersect_key($payload['failureReports']['sources'][0], array_flip(['ip', 'count', 'domains', 'orgName', 'orgCountry'])));
        self::assertSame('203.0.113.9', $payload['failureReports']['sources'][1]['ip']);
        self::assertSame(1, $payload['failureReports']['sources'][1]['count']);
        self::assertNull($payload['failureReports']['sources'][1]['orgName']);
    }

    private function createTlsReport(string $reportId, ?\DateTimeImmutable $begin = null): TlsReport
    {
        $begin ??= new \DateTimeImmutable('-2 days');
        $report = new TlsReport('Example Reporter', $reportId, $begin, $begin->modify('+1 day'), '{}', new \DateTimeImmutable(), ReportSource::UPLOAD, 'tls@example.net', '<'.$reportId.'@example.net>');
        $this->entityManager->persist($report);

        return $report;
    }

    /**
     * @param list<array<string, int|string>> $failureDetails
     */
    private function addTlsPolicy(TlsReport $report, string $type, string $domain, int $successful, int $failed, array $failureDetails): void
    {
        $policy = new TlsReportPolicy($report, $type, $domain, [], [], $successful, $failed, $failureDetails);
        $report->addPolicy($policy);
        $this->entityManager->persist($policy);
    }

    private function createFailureReport(?string $authFailure, ?string $sourceIp, string $domain, ?\DateTimeImmutable $receivedAt = null): void
    {
        $report = new FailureReport($receivedAt ?? new \DateTimeImmutable('-1 day'), ReportSource::UPLOAD, '<'.bin2hex(random_bytes(6)).'@example.net>', 'ruf@example.net', '');
        $report
            ->setAuthFailure($authFailure)
            ->setSourceIp($sourceIp)
            ->setReportedDomain($domain)
        ;
        $this->entityManager->persist($report);
    }

    private function createReportRecord(
        Report $report,
        int $count,
        DispositionType $disposition,
        string $sourceIp = '192.0.2.1',
        ?IpInfo $sourceIpInfo = null,
        bool $aligned = true,
    ): ReportRecord {
        $record = new ReportRecord();
        $record
            ->setReport($report)
            ->setSourceIp($sourceIp)
            ->setSourceIpInfo($sourceIpInfo)
            ->setCount($count)
            ->setDisposition($disposition)
            ->setDkimAlign($aligned ? DKIMAlign::PASS : DKIMAlign::FAIL)
            ->setSpfAlign($aligned ? SPFAlign::PASS : SPFAlign::FAIL)
            ->setDkimAuth('pass')
            ->setDkimDomain('example.com')
            ->setDkimSelector('selector')
            ->setSpfAuth(SPFResult::PASS)
            ->setSpfDomain('example.com')
        ;

        $this->entityManager->persist($record);

        return $record;
    }
}
