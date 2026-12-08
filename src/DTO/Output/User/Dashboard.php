<?php

declare(strict_types=1);

namespace App\DTO\Output\User;

final class Dashboard
{
    /**
     * @param array{successfulSessions: int, failedSessions: int, failedTrend: float, domains: list<array{domain: string, successfulSessions: int, failedSessions: int}>} $tls            SMTP TLS reports, by the period they began in
     * @param array{count: int, trend: float, domains: list<array{domain: null|string, count: int}>}                                                                      $failureReports DMARC failure reports, by when they arrived
     */
    public function __construct(
        public int $reportCount,
        public float $reportTrend,
        public int $messageCount,
        public float $messageTrend,
        public float $passRate,
        public float $passTrend,
        public int $threatsBlockedCount,
        public float $threatsBlockedTrend,
        public array $messageCountByDate,
        public array $threatCountByDate,
        public array $compliance,
        public array $complianceTrend,
        public int $newDomainCount,
        public float $newDomainTrend,
        public array $newDomains,
        public array $topOffenders,
        public array $topSenders,
        public array $sourceCountryDistribution,
        public array $topReportingOrganizations,
        public array $tls = ['successfulSessions' => 0, 'failedSessions' => 0, 'failedTrend' => 0.0, 'domains' => []],
        public array $failureReports = ['count' => 0, 'trend' => 0.0, 'domains' => []],
    ) {}
}
