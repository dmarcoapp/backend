<?php

declare(strict_types=1);

namespace App\Tests\Service\User\DMARC;

use App\DTO\Output\User\WeeklyOverview\DomainSummary;
use App\DTO\Output\User\WeeklyOverview\Finding;
use App\DTO\Output\User\WeeklyOverview\SourceSummary;
use App\DTO\Output\User\WeeklyOverview\TrafficTotals;
use App\DTO\Output\User\WeeklyOverview\WeeklyOverview;
use App\Enum\User\WeeklyFindingType;

/**
 * Weekly overviews for the shapes the email takes.
 */
final class WeeklyOverviewFixture
{
    public static function needingAttention(): WeeklyOverview
    {
        $monitored = self::domain('example.org', 1, 'none', new TrafficTotals(2428, 1241, 1187, 0), needsAttention: true);
        $enforced = self::domain('example.com', 2, 'reject', new TrafficTotals(7293, 6704, 0, 589));
        $new = self::domain('example.net', 3, 'quarantine', new TrafficTotals(928, 549, 0, 379), isNew: true);

        return self::overview(
            traffic: new TrafficTotals(10649, 8494, 1187, 968),
            previousTraffic: new TrafficTotals(9192, 7914, 1019, 256),
            domains: [$monitored, $enforced, $new],
            findings: [
                new Finding(
                    type: WeeklyFindingType::UNALIGNED_SERVICE,
                    domain: $monitored,
                    messages: 956,
                    delivered: 956,
                    sourceCount: 2,
                    // Names come from WHOIS, so the email must escape them.
                    topSource: new SourceSummary('198.51.100.10', 'Mail <Service> Inc', 'United States', 900),
                    signingDomain: 'mailer.example',
                ),
                new Finding(
                    type: WeeklyFindingType::DELIVERED_FAILURES,
                    domain: $monitored,
                    messages: 231,
                    delivered: 231,
                    sourceCount: 1,
                    topSource: new SourceSummary('203.0.113.61', 'Hosting & Co', 'Poland', 231),
                ),
                new Finding(type: WeeklyFindingType::NEW_DOMAIN, domain: $new, messages: 928),
            ],
            tlsDomains: [
                ['domain' => 'example.org', 'successfulSessions' => 1000, 'failedSessions' => 25],
                ['domain' => 'example.com', 'successfulSessions' => 4000, 'failedSessions' => 0],
            ],
            failureReports: [['domain' => 'example.org', 'count' => 3], ['domain' => null, 'count' => 1]],
        );
    }

    public static function healthy(): WeeklyOverview
    {
        $domain = self::domain('example.com', 2, 'reject', new TrafficTotals(7293, 7000, 0, 293));

        return self::overview(
            traffic: $domain->traffic,
            previousTraffic: new TrafficTotals(7100, 6900, 0, 200),
            domains: [$domain],
            tlsDomains: [['domain' => 'example.com', 'successfulSessions' => 900, 'failedSessions' => 0]],
            findings: [],
        );
    }

    /**
     * Enforced policies, with receivers delivering some failing mail anyway,
     * which is theirs to decide and no reason for alarm.
     */
    public static function healthyWithOverrides(): WeeklyOverview
    {
        $domain = self::domain('example.com', 2, 'reject', new TrafficTotals(7293, 7000, 12, 281));

        return self::overview(
            traffic: $domain->traffic,
            previousTraffic: new TrafficTotals(7100, 6900, 0, 200),
            domains: [$domain],
            findings: [],
            reportingOrganizations: [],
        );
    }

    /**
     * The first week with reports, a single message failing on its own, and
     * the subdomains left open.
     */
    public static function firstWeek(): WeeklyOverview
    {
        $domain = self::domain('example.com', 2, 'reject', new TrafficTotals(41, 40, 1, 0), needsAttention: true, isNew: true, subdomainPolicy: 'none');

        return self::overview(
            traffic: $domain->traffic,
            previousTraffic: new TrafficTotals(),
            domains: [$domain],
            findings: [
                new Finding(
                    type: WeeklyFindingType::DELIVERED_FAILURES,
                    domain: $domain,
                    messages: 1,
                    delivered: 1,
                    sourceCount: 1,
                    topSource: new SourceSummary('203.0.113.9', null, null, 1),
                ),
                new Finding(type: WeeklyFindingType::NEW_DOMAIN, domain: $domain, messages: 41),
            ],
            reportCount: 1,
            reportingOrganizations: ['google.com'],
        );
    }

    /**
     * A service whose mail was all rejected next to forged mail that was
     * delivered, so the delivered failures did not come from the service.
     * Also a domain that went quiet.
     */
    public static function blockedServiceAndQuietDomain(): WeeklyOverview
    {
        $domain = self::domain('example.org', 1, 'quarantine', new TrafficTotals(1000, 800, 50, 150), needsAttention: true, percent: 25);
        $quiet = self::domain('example.net', 3, null, new TrafficTotals());

        return self::overview(
            traffic: $domain->traffic,
            previousTraffic: new TrafficTotals(1500, 1200, 40, 160),
            domains: [$domain],
            findings: [
                new Finding(
                    type: WeeklyFindingType::UNALIGNED_SERVICE,
                    domain: $domain,
                    messages: 100,
                    rejected: 0,
                    quarantined: 100,
                    sourceCount: 1,
                    topSource: new SourceSummary('198.51.100.20', 'Billing', 'Germany', 100),
                    signingDomain: 'billing.example',
                ),
                new Finding(
                    type: WeeklyFindingType::DELIVERED_FAILURES,
                    domain: $domain,
                    messages: 50,
                    delivered: 50,
                    sourceCount: 3,
                    topSource: new SourceSummary('203.0.113.7', 'Hosting', 'Poland', 30),
                ),
                new Finding(type: WeeklyFindingType::QUIET_DOMAIN, domain: $quiet, messages: 500),
            ],
        );
    }

    /**
     * A domain that tightened its policy and passes more often, another that
     * went quiet while a mailbox fails, a newer release, and TLS reports.
     */
    public static function changesAndAFailingMailbox(): WeeklyOverview
    {
        $domain = self::domain(
            'example.com',
            2,
            'quarantine',
            new TrafficTotals(1000, 950, 0, 50),
            previousTraffic: new TrafficTotals(900, 810, 90, 0),
            previousPolicy: 'none',
        );
        $quiet = self::domain('example.net', 3, null, new TrafficTotals());

        return self::overview(
            traffic: $domain->traffic,
            previousTraffic: new TrafficTotals(1400, 1210, 90, 0),
            domains: [$domain],
            findings: [new Finding(type: WeeklyFindingType::QUIET_DOMAIN, domain: $quiet, messages: 500)],
            tlsDomains: [['domain' => 'example.com', 'successfulSessions' => 90, 'failedSessions' => 0]],
            failureReports: [['domain' => 'example.com', 'count' => 2]],
            tlsReportCount: 3,
            failingMailboxes: ['Reports'],
            availableUpdate: '0.11',
        );
    }

    public static function withoutReportsAndAFailingMailbox(): WeeklyOverview
    {
        return self::overview(
            traffic: new TrafficTotals(),
            previousTraffic: new TrafficTotals(),
            domains: [],
            findings: [],
            reportCount: 0,
            reportingOrganizations: [],
            failingMailboxes: ['Reports', 'Backup'],
        );
    }

    /**
     * More domains needing attention than a channel message names.
     */
    public static function manyDomainsNeedingAttention(int $count): WeeklyOverview
    {
        $domains = [];
        $findings = [];
        for ($i = 1; $i <= $count; ++$i) {
            $domain = self::domain(sprintf('d%d.example', $i), $i, 'none', new TrafficTotals(100, 90, 10, 0), needsAttention: true);
            $domains[] = $domain;
            $findings[] = new Finding(
                type: WeeklyFindingType::DELIVERED_FAILURES,
                domain: $domain,
                messages: 10,
                delivered: 10,
                sourceCount: 1,
                topSource: new SourceSummary(sprintf('203.0.113.%d', $i), null, null, 10),
            );
        }

        return self::overview(
            traffic: new TrafficTotals(100 * $count, 90 * $count, 10 * $count, 0),
            previousTraffic: new TrafficTotals(),
            domains: $domains,
            findings: $findings,
        );
    }

    public static function withoutReports(): WeeklyOverview
    {
        return self::overview(
            traffic: new TrafficTotals(),
            previousTraffic: new TrafficTotals(),
            domains: [],
            findings: [],
            reportCount: 0,
            reportingOrganizations: [],
        );
    }

    private static function domain(
        string $name,
        int $id,
        ?string $policy,
        TrafficTotals $traffic,
        bool $needsAttention = false,
        bool $isNew = false,
        ?int $percent = 100,
        ?string $subdomainPolicy = null,
        ?TrafficTotals $previousTraffic = null,
        ?string $previousPolicy = null,
    ): DomainSummary {
        return new DomainSummary(
            domain: $name,
            domainId: \sprintf('0192e0c4-0000-7000-8000-%012d', $id),
            policy: $policy,
            policyPercent: $percent,
            subdomainPolicy: $subdomainPolicy,
            isNew: $isNew,
            needsAttention: $needsAttention,
            traffic: $traffic,
            previousTraffic: $previousTraffic,
            previousPolicy: $previousPolicy,
            previousPolicyPercent: null === $previousPolicy ? null : 100,
        );
    }

    /**
     * @param list<DomainSummary> $domains
     * @param list<Finding>       $findings
     * @param list<string>        $reportingOrganizations
     * @param list<array{domain: string, successfulSessions: int, failedSessions: int}> $tlsDomains
     * @param list<array{domain: null|string, count: int}>                              $failureReports
     * @param list<string>                                                              $failingMailboxes
     */
    private static function overview(
        TrafficTotals $traffic,
        TrafficTotals $previousTraffic,
        array $domains,
        array $findings,
        int $reportCount = 57,
        array $reportingOrganizations = ['google.com', 'Enterprise Outlook', 'Yahoo'],
        array $tlsDomains = [],
        array $failureReports = [],
        int $tlsReportCount = 0,
        array $failingMailboxes = [],
        ?string $availableUpdate = null,
    ): WeeklyOverview {
        return new WeeklyOverview(
            periodStart: new \DateTimeImmutable('2026-10-12 00:00:00'),
            periodEnd: new \DateTimeImmutable('2026-10-18 00:00:00'),
            previousPeriodStart: new \DateTimeImmutable('2026-10-05 00:00:00'),
            previousPeriodEnd: new \DateTimeImmutable('2026-10-11 00:00:00'),
            reportCount: $reportCount,
            reportingOrganizations: $reportingOrganizations,
            traffic: $traffic,
            previousTraffic: $previousTraffic,
            domains: $domains,
            findings: $findings,
            reportAddress: 'postbox-token@aggregate-reports.example.test',
            tlsDomains: $tlsDomains,
            failureReports: $failureReports,
            tlsReportCount: $tlsReportCount,
            failingMailboxes: $failingMailboxes,
            availableUpdate: $availableUpdate,
        );
    }
}
