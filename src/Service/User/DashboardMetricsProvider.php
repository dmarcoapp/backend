<?php

declare(strict_types=1);

namespace App\Service\User;

use App\DTO\Output\User\Dashboard;
use App\Helper\Date;
use App\Helper\Trend;
use App\Repository\DMARC\DomainRepository;
use App\Repository\DMARC\FailureReportRepository;
use App\Repository\DMARC\ReportRepository;
use App\Repository\TLS\TlsReportRepository;

final readonly class DashboardMetricsProvider
{
    /** How many domains the TLS and failure report cards list. */
    private const int DOMAIN_LIMIT = 5;

    public function __construct(
        private ReportRepository $reportRepository,
        private DomainRepository $domainRepository,
        private TlsReportRepository $tlsReportRepository,
        private FailureReportRepository $failureReportRepository,
    ) {}

    public function provide(int $periodDays): Dashboard
    {
        $currentPeriod = Date::createDatePeriod($periodDays);
        $previousPeriod = Date::createDatePeriod($periodDays, true);

        $reportCount = $this->reportRepository->getReportCountInDatePeriod($currentPeriod);
        $previousReportCount = $this->reportRepository->getReportCountInDatePeriod($previousPeriod);

        $messageCount = $this->reportRepository->getSumCountInDatePeriod($currentPeriod);
        $previousMessageCount = $this->reportRepository->getSumCountInDatePeriod($previousPeriod);

        $passRate = $this->reportRepository->getPassRate($currentPeriod);
        $previousPassRate = $this->reportRepository->getPassRate($previousPeriod);

        $threatsBlockedCount = $this->reportRepository->getThreatCount($currentPeriod);
        $previousThreatsBlockedCount = $this->reportRepository->getThreatCount($previousPeriod);

        $messageCountByDate = $this->reportRepository->getMessageCountByDate($currentPeriod);
        $threatCountByDate = $this->reportRepository->getThreatCountByDate($currentPeriod);

        [$complianceAverage] = $this->reportRepository->getComplianceAverage($currentPeriod);
        [$previousComplianceAverage] = $this->reportRepository->getComplianceAverage($previousPeriod);

        $newDomainCount = $this->domainRepository->getNewDomainCount($currentPeriod);
        $previousNewDomainCount = $this->domainRepository->getNewDomainCount($previousPeriod);
        $newDomains = $this->domainRepository->getNewDomains($currentPeriod);
        $topOffenders = $this->reportRepository->getOffendersInDatePeriod($currentPeriod);
        $topSenders = $this->reportRepository->getTopSendersInDatePeriod($currentPeriod);
        $sourceCountryDistribution = $this->reportRepository->getSourceCountryDistributionInDatePeriod($currentPeriod);
        $topReportingOrganizations = $this->reportRepository->getTopReportingOrganizationsInDatePeriod($currentPeriod);

        return new Dashboard(
            reportCount: $reportCount,
            reportTrend: Trend::calculate((float) $reportCount, (float) $previousReportCount),
            messageCount: $messageCount,
            messageTrend: Trend::calculate((float) $messageCount, (float) $previousMessageCount),
            passRate: $passRate,
            passTrend: Trend::calculate($passRate, $previousPassRate),
            threatsBlockedCount: $threatsBlockedCount,
            threatsBlockedTrend: Trend::calculate((float) $threatsBlockedCount, (float) $previousThreatsBlockedCount),
            messageCountByDate: $messageCountByDate,
            threatCountByDate: $threatCountByDate,
            compliance: [
                'dmarc' => (float) $complianceAverage['dmarc'],
                'dkim' => (float) $complianceAverage['dkim'],
                'spf' => (float) $complianceAverage['spf'],
            ],
            complianceTrend: [
                'dmarc' => Trend::calculate((float) $complianceAverage['dmarc'], (float) $previousComplianceAverage['dmarc']),
                'dkim' => Trend::calculate((float) $complianceAverage['dkim'], (float) $previousComplianceAverage['dkim']),
                'spf' => Trend::calculate((float) $complianceAverage['spf'], (float) $previousComplianceAverage['spf']),
            ],
            newDomainCount: $newDomainCount,
            newDomainTrend: Trend::calculate((float) $newDomainCount, (float) $previousNewDomainCount),
            newDomains: $newDomains,
            topOffenders: $topOffenders,
            topSenders: $topSenders,
            sourceCountryDistribution: $sourceCountryDistribution,
            topReportingOrganizations: $topReportingOrganizations,
            tls: $this->tls($currentPeriod, $previousPeriod),
            failureReports: $this->failureReports($currentPeriod, $previousPeriod),
        );
    }

    /**
     * Sessions in the SMTP TLS reports, and the domains with the most failed
     * ones, then the most sessions.
     *
     * @return array{successfulSessions: int, failedSessions: int, failedTrend: float, domains: list<array{domain: string, successfulSessions: int, failedSessions: int}>}
     */
    private function tls(\DatePeriod $currentPeriod, \DatePeriod $previousPeriod): array
    {
        [$from, $to] = self::bounds($currentPeriod);
        $current = $this->tlsReportRepository->getSessionTotals($from, $to);
        $previous = $this->tlsReportRepository->getSessionTotals(...self::bounds($previousPeriod));

        $domains = $this->tlsReportRepository->getSessionsByDomain($from, $to);
        usort($domains, static fn (array $a, array $b): int => [$b['failed'], $b['successful'] + $b['failed'], $a['domain']]
            <=> [$a['failed'], $a['successful'] + $a['failed'], $b['domain']]);

        return [
            'successfulSessions' => $current['successful'],
            'failedSessions' => $current['failed'],
            'failedTrend' => Trend::calculate((float) $current['failed'], (float) $previous['failed']),
            'domains' => array_map(static fn (array $row): array => [
                'domain' => $row['domain'],
                'successfulSessions' => $row['successful'],
                'failedSessions' => $row['failed'],
            ], array_slice($domains, 0, self::DOMAIN_LIMIT)),
        ];
    }

    /**
     * The failure reports that arrived, and the domains with the most.
     *
     * @return array{count: int, trend: float, domains: list<array{domain: null|string, count: int}>}
     */
    private function failureReports(\DatePeriod $currentPeriod, \DatePeriod $previousPeriod): array
    {
        [$from, $to] = self::bounds($currentPeriod);
        $count = $this->failureReportRepository->countReceivedBetween($from, $to);
        $previousCount = $this->failureReportRepository->countReceivedBetween(...self::bounds($previousPeriod));

        $byDomain = $this->failureReportRepository->countByDomain($from, $to);
        arsort($byDomain);
        $domains = [];
        foreach (array_slice($byDomain, 0, self::DOMAIN_LIMIT, true) as $domain => $reports) {
            // Array keys made of digits turn into integers, hence the cast.
            $domains[] = ['domain' => '' === (string) $domain ? null : (string) $domain, 'count' => $reports];
        }

        return [
            'count' => $count,
            'trend' => Trend::calculate((float) $count, (float) $previousCount),
            'domains' => $domains,
        ];
    }

    /**
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private static function bounds(\DatePeriod $period): array
    {
        $start = \DateTimeImmutable::createFromInterface($period->getStartDate());
        $end = $period->getEndDate();

        return [$start, null === $end ? $start->modify('+1 day') : \DateTimeImmutable::createFromInterface($end)];
    }
}
