<?php

declare(strict_types=1);

namespace App\Tests\Controller\User;

use App\Controller\User\DashboardController;
use App\DTO\Input\DMARC\DashboardSettings;
use App\DTO\Output\User\Dashboard;
use App\Repository\DMARC\DomainRepository;
use App\Repository\DMARC\FailureReportRepository;
use App\Repository\DMARC\ReportRepository;
use App\Repository\TLS\TlsReportRepository;
use App\Service\User\DashboardMetricsProvider;
use App\Service\User\DMARC\WeeklyOverviewProvider;
use App\Tests\Support\PlatformSettingsTestFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * @internal
 */
#[CoversClass(DashboardController::class)]
final class DashboardControllerUnitTest extends TestCase
{
    public function testGetReturnsCachedDashboardResponse(): void
    {
        $settings = new DashboardSettings(7);
        $dashboard = new Dashboard(
            reportCount: 1,
            reportTrend: 0.0,
            messageCount: 1,
            messageTrend: 0.0,
            passRate: 1.0,
            passTrend: 0.0,
            threatsBlockedCount: 0,
            threatsBlockedTrend: 0.0,
            messageCountByDate: [],
            threatCountByDate: [],
            compliance: [],
            complianceTrend: [],
            newDomainCount: 0,
            newDomainTrend: 0.0,
            newDomains: [],
            topOffenders: [],
            topSenders: [],
            sourceCountryDistribution: [],
            topReportingOrganizations: [],
        );

        $reportRepository = $this->createStub(ReportRepository::class);
        $reportRepository->method('getReportCountInDatePeriod')->willReturn(1);
        $reportRepository->method('getSumCountInDatePeriod')->willReturn(1);
        $reportRepository->method('getPassRate')->willReturn(1.0);
        $reportRepository->method('getThreatCount')->willReturn(0);
        $reportRepository->method('getMessageCountByDate')->willReturn([]);
        $reportRepository->method('getThreatCountByDate')->willReturn([]);
        $reportRepository
            ->method('getComplianceAverage')
            ->willReturn([['dmarc' => 0.0, 'dkim' => 0.0, 'spf' => 0.0]])
        ;
        $reportRepository->method('getOffendersInDatePeriod')->willReturn([]);
        $reportRepository->method('getTopSendersInDatePeriod')->willReturn([]);
        $reportRepository->method('getSourceCountryDistributionInDatePeriod')->willReturn([]);
        $reportRepository->method('getTopReportingOrganizationsInDatePeriod')->willReturn([]);

        $domainRepository = $this->createStub(DomainRepository::class);
        $domainRepository->method('getNewDomainCount')->willReturn(0);
        $domainRepository->method('getNewDomains')->willReturn([]);

        $tlsReportRepository = $this->createStub(TlsReportRepository::class);
        $tlsReportRepository->method('getSessionTotals')->willReturn(['successful' => 0, 'failed' => 0]);
        $tlsReportRepository->method('getSessionsByDomain')->willReturn([]);
        $failureReportRepository = $this->createStub(FailureReportRepository::class);
        $failureReportRepository->method('countReceivedBetween')->willReturn(0);
        $failureReportRepository->method('countByDomain')->willReturn([]);

        $reportRepository->method('getTrafficByDomain')->willReturn([]);
        $reportRepository->method('getFailingSources')->willReturn([]);
        $reportRepository->method('getLatestPolicyByDomain')->willReturn([]);
        $reportRepository->method('getFailedDeliveredCountByDate')->willReturn([]);
        $domainRepository->method('findBy')->willReturn([]);
        $intakeAddresses = PlatformSettingsTestFactory::intakeAddresses();

        $metrics = new DashboardMetricsProvider(
            $reportRepository,
            $domainRepository,
            $tlsReportRepository,
            $failureReportRepository,
            new WeeklyOverviewProvider(
                $reportRepository,
                $domainRepository,
                $intakeAddresses,
                new MockClock(),
                $tlsReportRepository,
                $failureReportRepository,
                PlatformSettingsTestFactory::intakeStatus(),
                PlatformSettingsTestFactory::releaseChecker(),
            ),
            PlatformSettingsTestFactory::intakeStatus(),
            $intakeAddresses,
            PlatformSettingsTestFactory::provider(),
        );

        $cache = $this->createMock(CacheInterface::class);
        $cache
            ->expects(self::once())
            ->method('get')
            ->with('dashboard-7')
            ->willReturnCallback(static function (string $key, callable $callback): mixed {
                $item = new class implements ItemInterface {
                    public function getKey(): string
                    {
                        return 'key';
                    }

                    public function get(): mixed
                    {
                        return null;
                    }

                    public function isHit(): bool
                    {
                        return false;
                    }

                    public function set(mixed $value): static
                    {
                        return $this;
                    }

                    public function expiresAt(?\DateTimeInterface $expiration): static
                    {
                        return $this;
                    }

                    public function expiresAfter(\DateInterval|int|null $time): static
                    {
                        return $this;
                    }

                    public function tag(iterable|string $tags): static
                    {
                        return $this;
                    }

                    public function getMetadata(): array
                    {
                        return [];
                    }
                };

                $response = $callback($item);
                self::assertInstanceOf(JsonResponse::class, $response);

                return $response;
            })
        ;

        $controller = new DashboardController($cache, $metrics);
        $response = $controller->get($settings);

        self::assertSame(200, $response->getStatusCode());
    }
}
