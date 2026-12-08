<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\DMARC\Domain;
use App\Repository\Platform\PlatformSettingsRepository;
use App\Service\Metrics\MetricsToken;
use App\Service\Release\ReleaseChecker;
use App\Enum\Email\ReportSource;
use App\Service\Intake\IncomingReport;
use App\Service\TLS\TlsReportIngestor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 *
 * @coversNothing
 */
final class MetricsTest extends ApiIntegrationTestCase
{
    private const string PASSWORD = 'Str0ngPassw0rd!@#';

    protected function setUp(): void
    {
        parent::setUp();

        $this->removeReportData();
        $this->removeAccounts();
        $settings = self::getContainer()->get(PlatformSettingsRepository::class)->get();
        // The update check would ask GitHub.
        $settings->setMetricsEnabled(false)->setMetricsTokenHash(null)->setUpdateCheckEnabled(false);
        $this->entityManager->flush();
    }

    public function testIsGoneUntilSwitchedOn(): void
    {
        $token = self::getContainer()->get(MetricsToken::class)->create();

        self::assertSame(404, $this->scrape($token)->getStatusCode());
    }

    public function testNeedsTheCurrentToken(): void
    {
        $this->createAccount('metrics@example.com', self::PASSWORD);
        $login = $this->login('metrics@example.com', self::PASSWORD);

        $patch = $this->requestJson('PATCH', '/v1/platform/settings', ['metricsEnabled' => true], $this->authorizeHeaders($login));
        self::assertTrue(json_decode((string) $patch->getContent(), true, 512, JSON_THROW_ON_ERROR)['metricsEnabled']);

        $noToken = $this->scrape(null);
        self::assertSame(401, $noToken->getStatusCode());
        self::assertSame('Bearer', $noToken->headers->get('WWW-Authenticate'));

        $created = $this->requestJson('POST', '/v1/platform/metrics-token', headers: $this->authorizeHeaders($login));
        self::assertSame(201, $created->getStatusCode());
        $first = json_decode((string) $created->getContent(), true, 512, JSON_THROW_ON_ERROR)['token'];
        self::assertStringStartsWith(MetricsToken::PREFIX, $first);
        self::assertSame(200, $this->scrape($first)->getStatusCode());

        // A new token replaces the old.
        $second = json_decode((string) $this->requestJson('POST', '/v1/platform/metrics-token', headers: $this->authorizeHeaders($login))->getContent(), true, 512, JSON_THROW_ON_ERROR)['token'];
        self::assertSame(401, $this->scrape($first)->getStatusCode());
        self::assertSame(200, $this->scrape($second)->getStatusCode());

        $settings = json_decode((string) $this->requestJson('GET', '/v1/platform/settings', headers: $this->authorizeHeaders($login))->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($settings['metricsTokenSet']);

        self::assertSame(204, $this->requestJson('DELETE', '/v1/platform/metrics-token', headers: $this->authorizeHeaders($login))->getStatusCode());
        self::assertSame(401, $this->scrape($second)->getStatusCode());
    }

    public function testWritesThePrometheusTextFormat(): void
    {
        $settings = self::getContainer()->get(PlatformSettingsRepository::class)->get();
        $settings->setMetricsEnabled(true);
        $this->entityManager->persist(new Domain('example.com')->setDmarcRecord('v=DMARC1; p=quarantine; pct=50; sp=none'));
        $this->entityManager->persist(new Domain('no-record.example'));
        $this->entityManager->flush();
        $token = self::getContainer()->get(MetricsToken::class)->create();
        $this->tlsReport(new \DateTimeImmutable('yesterday', new \DateTimeZone('UTC')), 'recent');
        // Older than the window, so not counted.
        $this->tlsReport(new \DateTimeImmutable('-30 days', new \DateTimeZone('UTC')), 'old');

        $response = $this->scrape($token);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/plain; version=0.0.4; charset=utf-8', $response->headers->get('Content-Type'));
        $body = (string) $response->getContent();
        self::assertMatchesRegularExpression('/^dmarco_info\{version="[^"]+"\} 1$/m', $body);
        self::assertStringContainsString("# TYPE dmarco_domains gauge\ndmarco_domains 2\n", $body);
        foreach (['dmarco_dmarc_messages', 'dmarco_dmarc_messages_failed_delivered', 'dmarco_dmarc_messages_yesterday', 'dmarco_dmarc_messages_failed_delivered_yesterday', 'dmarco_reports', 'dmarco_report_last_received_timestamp_seconds', 'dmarco_domain_active', 'dmarco_domain_policy', 'dmarco_tls_sessions', 'dmarco_failure_reports', 'dmarco_mailbox_up', 'dmarco_queue_messages'] as $metric) {
            self::assertStringContainsString('# TYPE '.$metric.' gauge', $body);
        }
        // Off, so not asked.
        self::assertStringNotContainsString('dmarco_update_available', $body);

        // Only the report of yesterday is in the window.
        self::assertStringContainsString('dmarco_reports{type="aggregate"} 0'."\n", $body);
        self::assertStringContainsString('dmarco_reports{type="tls"} 1'."\n", $body);
        self::assertStringContainsString('dmarco_reports{type="failure"} 0'."\n", $body);
        self::assertMatchesRegularExpression('/^dmarco_report_last_received_timestamp_seconds\{type="tls"\} \d+$/m', $body);
        self::assertStringNotContainsString('dmarco_report_last_received_timestamp_seconds{type="aggregate"}', $body);

        self::assertStringContainsString('dmarco_domain_active{domain="example.com"} 1'."\n", $body);
        self::assertStringContainsString('dmarco_domain_policy{domain="example.com",policy="quarantine",subdomain_policy="none"} 50'."\n", $body);
        self::assertStringNotContainsString('dmarco_domain_policy{domain="no-record.example"', $body);
        self::assertStringContainsString('dmarco_tls_sessions{domain="example.com",result="successful"} 10'."\n", $body);
        self::assertStringContainsString('dmarco_tls_sessions{domain="example.com",result="failed"} 2'."\n", $body);
    }

    public function testSaysWhetherANewerReleaseIsOutWhileTheCheckIsOn(): void
    {
        $settings = self::getContainer()->get(PlatformSettingsRepository::class)->get();
        $settings->setMetricsEnabled(true)->setUpdateCheckEnabled(true);
        $this->entityManager->flush();
        $token = self::getContainer()->get(MetricsToken::class)->create();
        // What the daily check found, so GitHub is not asked.
        $cache = self::getContainer()->get('cache.app');
        $cache->delete(ReleaseChecker::CACHE_KEY);
        $cache->get(ReleaseChecker::CACHE_KEY, static fn (): array => ['backend' => '999.0', 'checkedAt' => '2026-12-08T00:00:00+00:00', 'dashboard' => '999.0']);

        $body = (string) $this->scrape($token)->getContent();
        $cache->delete(ReleaseChecker::CACHE_KEY);

        // The test build calls itself "dev", which is never behind a release;
        // ReleaseCheckerTest covers the comparison.
        self::assertStringContainsString("# TYPE dmarco_update_available gauge\ndmarco_update_available 0\n", $body);
    }

    private function tlsReport(\DateTimeImmutable $begin, string $id): void
    {
        self::getContainer()->get(TlsReportIngestor::class)->ingest(new IncomingReport(
            source: ReportSource::UPLOAD,
            messageId: $id,
            fromAddress: 'tls@reporter.example',
            toAddress: 'api',
            filename: 'report.json',
            content: (string) json_encode([
                'organization-name' => 'Reporter',
                'date-range' => ['start-datetime' => $begin->format(\DATE_ATOM), 'end-datetime' => $begin->modify('+1 day -1 second')->format(\DATE_ATOM)],
                'report-id' => $id,
                'policies' => [[
                    'policy' => ['policy-type' => 'sts', 'policy-domain' => 'example.com'],
                    'summary' => ['total-successful-session-count' => 10, 'total-failure-session-count' => 2],
                ]],
            ]),
        ));
    }

    private function scrape(?string $token): Response
    {
        if (!self::$booted) {
            self::bootKernel();
        }
        $request = Request::create('/v1/metrics');
        if (null !== $token) {
            $request->headers->set('Authorization', 'Bearer '.$token);
        }

        return self::$kernel->handle($request);
    }
}
