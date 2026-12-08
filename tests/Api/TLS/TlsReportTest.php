<?php

declare(strict_types=1);

namespace App\Tests\Api\TLS;

use App\Entity\TLS\TlsReport;
use App\Entity\User\BlocklistEntry;
use App\Enum\Email\ReportSource;
use App\Enum\User\BlocklistEntryKind;
use App\Repository\Platform\PlatformSettingsRepository;
use App\Service\Intake\ApiIntakeKeys;
use App\Service\TLS\TlsReportExporter;
use App\Tests\Api\ApiIntegrationTestCase;
use App\Tests\Service\TLS\TlsReportParserTest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 *
 * @coversNothing
 */
final class TlsReportTest extends ApiIntegrationTestCase
{
    private const string PASSWORD = 'Str0ngPassw0rd!@#';

    private string $email;

    protected function setUp(): void
    {
        parent::setUp();

        $this->removeReportData();
        $this->entityManager->createQuery('DELETE FROM '.BlocklistEntry::class)->execute();
        $settings = self::getContainer()->get(PlatformSettingsRepository::class)->get();
        $settings->setApiIntakeEnabled(true)->setUploadEndpointEnabled(true);
        $this->entityManager->flush();

        $this->email = 'tls-'.uniqid('', true).'@example.com';
        $this->createAccount($this->email, self::PASSWORD);
    }

    public function testStoresAnUploadedReportInEveryFormItArrivesIn(): void
    {
        $token = $this->uploadToken();

        $plain = $this->upload(TlsReportParserTest::rfcReport(), $token);
        self::assertSame(202, $plain->getStatusCode(), (string) $plain->getContent());
        self::assertSame(202, $this->upload((string) gzencode($this->report('gzip')), $token)->getStatusCode());
        self::assertSame(202, $this->upload($this->zip($this->report('zip')), $token)->getStatusCode());

        $again = $this->upload(TlsReportParserTest::rfcReport(), $token);
        self::assertSame(200, $again->getStatusCode());
        self::assertSame('{"status":"already_received"}', $again->getContent());

        $this->entityManager->clear();
        $reports = $this->entityManager->getRepository(TlsReport::class)->findBy([], ['reportId' => 'ASC']);
        self::assertCount(3, $reports);
        $rfc = $reports[0];
        self::assertSame('5065427c-23d3-47ca-b6e0-946ea0e8c4be', $rfc->getReportId());
        self::assertSame(ReportSource::UPLOAD, $rfc->getSource());
        self::assertSame(5326, $rfc->getSuccessfulSessions());
        self::assertSame(303, $rfc->getFailedSessions());
        self::assertNotNull($rfc->getApiKey());
    }

    public function testSaysWhyAReportCannotBeRead(): void
    {
        $response = $this->upload('{"organization-name": "x"}', $this->uploadToken());

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(
            ['error' => 'The file is not a readable SMTP TLS report: The report has no report-id.'],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testLeavesOutAPolicyForADomainOnTheBlocklist(): void
    {
        $this->entityManager->persist(new BlocklistEntry('blocked.example', BlocklistEntryKind::DOMAIN));
        $this->entityManager->flush();
        $token = $this->uploadToken();

        $mixed = $this->report('mixed', ['kept.example', 'blocked.example']);
        self::assertSame(202, $this->upload($mixed, $token)->getStatusCode());

        $only = $this->upload($this->report('only-blocked', ['blocked.example']), $token);
        self::assertSame(200, $only->getStatusCode());
        self::assertSame('{"status":"blocked"}', $only->getContent());

        $this->entityManager->clear();
        $reports = $this->entityManager->getRepository(TlsReport::class)->findAll();
        self::assertCount(1, $reports);
        self::assertCount(1, $reports[0]->getPolicies());
        self::assertSame('kept.example', $reports[0]->getPolicies()->first()->getPolicyDomain());
    }

    public function testListsShowsAndDeletesReports(): void
    {
        $upload = $this->uploadToken();
        $this->upload(TlsReportParserTest::rfcReport(), $upload);
        $this->upload($this->report('other', ['other.example']), $upload);
        $token = $this->login($this->email, self::PASSWORD);

        $list = $this->requestJson('GET', '/v1/tls/reports?filter[eq:policies.policyDomain]=company-y.example&sort[beginDate]=desc', headers: $this->authorizeHeaders($token));
        self::assertSame(200, $list->getStatusCode(), (string) $list->getContent());
        $payload = json_decode((string) $list->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $payload['meta']['totalCount']);
        self::assertSame('Company-X', $payload['items'][0]['organizationName']);
        self::assertSame(['company-y.example'], $payload['items'][0]['policyDomains']);
        self::assertNull($payload['items'][0]['policies']);
        $id = $payload['items'][0]['id'];

        $single = json_decode((string) $this->requestJson('GET', '/v1/tls/reports/'.$id, headers: $this->authorizeHeaders($token))->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('sts', $single['policies'][0]['policyType']);
        self::assertSame('certificate-expired', $single['policies'][0]['failureDetails'][0]['resultType']);

        $json = $this->requestJson('GET', '/v1/tls/reports/'.$id.'/json', headers: $this->authorizeHeaders($token));
        self::assertSame(TlsReportParserTest::rfcReport(), $json->getContent());
        self::assertSame('application/json', $json->headers->get('Content-Type'));

        self::assertSame(200, $this->requestJson('DELETE', '/v1/tls/reports', ['ids' => [$id]], $this->authorizeHeaders($token))->getStatusCode());
        self::assertSame(404, $this->requestJson('GET', '/v1/tls/reports/'.$id, headers: $this->authorizeHeaders($token))->getStatusCode());
    }

    public function testExportsThePoliciesTheFiltersSelect(): void
    {
        $upload = $this->uploadToken();
        $this->upload(TlsReportParserTest::rfcReport(), $upload);
        $this->upload($this->report('many', ['a.example', 'b.example', 'c.example']), $upload);
        $token = $this->login($this->email, self::PASSWORD);

        $csv = $this->requestJson('GET', '/v1/tls/reports/export?format=csv&filter[eq:policies.policyDomain]=b.example', headers: $this->authorizeHeaders($token));
        self::assertSame(200, $csv->getStatusCode());
        self::assertSame('text/csv; charset=utf-8', $csv->headers->get('Content-Type'));
        self::assertStringStartsWith('attachment; filename=tls-reports-', (string) $csv->headers->get('Content-Disposition'));
        $lines = explode("\n", trim($this->content($csv)));
        self::assertSame(implode(',', TlsReportExporter::COLUMNS), $lines[0]);
        // Only the policy of the domain asked for, not its report's other two.
        self::assertCount(2, $lines);
        self::assertSame('Reporter,tls-many,2026-12-06T00:00:00Z,2026-12-06T23:59:59Z,b.example,sts,mx.b.example,10,0,', $lines[1]);

        $json = $this->requestJson('GET', '/v1/tls/reports/export?format=json', headers: $this->authorizeHeaders($token));
        $rows = json_decode($this->content($json), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(4, $rows);
        $failed = array_values(array_filter($rows, static fn (array $row): bool => $row['failedSessions'] > 0));
        self::assertSame('company-y.example', $failed[0]['policyDomain']);
        self::assertSame('certificate-expired', $failed[0]['failureDetails'][0]['resultType']);

        self::assertSame(400, $this->requestJson('GET', '/v1/tls/reports/export?format=xml', headers: $this->authorizeHeaders($token))->getStatusCode());
    }

    public function testNeedsSigningIn(): void
    {
        self::assertSame(401, $this->requestJson('GET', '/v1/tls/reports')->getStatusCode());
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

    private function uploadToken(): string
    {
        return self::getContainer()->get(ApiIntakeKeys::class)->create('TLS')[1];
    }

    private function upload(string $content, string $token): Response
    {
        $request = Request::create('/v1/intake/reports', 'POST', content: $content);
        $request->headers->set('Content-Type', 'application/octet-stream');
        $request->headers->set('Authorization', 'Bearer '.$token);

        return self::$kernel->handle($request);
    }

    /**
     * @param list<string> $domains
     */
    private function report(string $id, array $domains = ['example.com']): string
    {
        return (string) json_encode([
            'organization-name' => 'Reporter',
            'date-range' => ['start-datetime' => '2026-12-06T00:00:00Z', 'end-datetime' => '2026-12-06T23:59:59Z'],
            'contact-info' => 'tls-reports@reporter.example',
            'report-id' => 'tls-'.$id,
            'policies' => array_map(static fn (string $domain): array => [
                'policy' => ['policy-type' => 'sts', 'policy-domain' => $domain, 'mx-host' => ['mx.'.$domain]],
                'summary' => ['total-successful-session-count' => 10, 'total-failure-session-count' => 0],
            ], $domains),
        ]);
    }

    private function zip(string $json): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'dmarco-test-');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('reporter!example.com!1700000000!1700086399.json', $json);
        $zip->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return $content;
    }
}
