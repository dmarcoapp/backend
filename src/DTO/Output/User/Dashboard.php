<?php

declare(strict_types=1);

namespace App\DTO\Output\User;

final class Dashboard
{
    /**
     * @param array{successfulSessions: int, failedSessions: int, failedTrend: float, domains: list<array{domain: string, successfulSessions: int, failedSessions: int}>, failureReasons: list<array{resultType: ?string, sessions: int}>, policies: array{types: list<array{policyType: string, domains: int, sessions: int}>, withoutPolicy: list<array{domain: string, sessions: int}>, withoutPolicyCount: int}} $tls                        SMTP TLS reports, by the period they began in
     * @param array{count: int, trend: float, domains: list<array{domain: null|string, count: int}>, authFailures: list<array{authFailure: ?string, count: int}>, sources: list<array{ip: string, count: int, domains: int, orgName: ?string, orgCountry: ?string, orgAbuseEmail: ?string, orgTechEmail: ?string, hostname: ?string, hostnameVerified: bool, service: ?string}>}                                     $failureReports             DMARC failure reports, by when they arrived
     * @param null|array{start: string, end: string, previousStart: string, previousEnd: string, comparable: bool}                                                                                                                                                                                                                                                                                                   $period                     the days shown and the days compared with, both ends included, in UTC; comparable is false when report retention has deleted part of the days compared with
     * @param array{aggregate: array{count: int, trend: float}, tls: array{count: int, trend: float}, failure: array{count: int, trend: float}}                                                                                                                                                                                                                                                                      $reports                    reports of each kind: aggregate and TLS by the day they began, failure by the day they arrived
     * @param array<string, int>                                                                                                                                                                                                                                                                                                                                                                                     $failedDeliveredCountByDate
     * @param array{domains: list<string>, findings: list<array<string, mixed>>}                                                                                                                                                                                                                                                                                                                                     $attention                  the domains that need attention and what to look at, as in the weekly overview
     * @param list<array<string, mixed>>                                                                                                                                                                                                                                                                                                                                                                             $domains                    every domain that reported, the ones needing attention first
     * @param null|array{reportAddress: ?string, lastReceived: array{aggregate: ?string, tls: ?string, failure: ?string}, mailboxes: list<array{name: string, failing: bool, consecutiveFailures: int, lastSuccessAt: ?string}>}                                                                                                                                                                                     $intake                     whether reports are coming in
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
        public array $tls = ['successfulSessions' => 0, 'failedSessions' => 0, 'failedTrend' => 0.0, 'domains' => [], 'failureReasons' => [], 'policies' => ['types' => [], 'withoutPolicy' => [], 'withoutPolicyCount' => 0]],
        public array $failureReports = ['count' => 0, 'trend' => 0.0, 'domains' => [], 'authFailures' => [], 'sources' => []],
        public ?array $period = null,
        public array $reports = ['aggregate' => ['count' => 0, 'trend' => 0.0], 'tls' => ['count' => 0, 'trend' => 0.0], 'failure' => ['count' => 0, 'trend' => 0.0]],
        // Messages that failed DMARC and were delivered all the same.
        public int $failedDeliveredCount = 0,
        public float $failedDeliveredTrend = 0.0,
        public array $failedDeliveredCountByDate = [],
        public array $attention = ['domains' => [], 'findings' => []],
        public array $domains = [],
        public ?array $intake = null,
    ) {}
}
