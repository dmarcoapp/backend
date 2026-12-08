<?php

declare(strict_types=1);

namespace App\Service\User;

use App\DTO\Output\User\Dashboard;
use App\DTO\Output\User\WeeklyOverview\DomainSummary;
use App\DTO\Output\User\WeeklyOverview\Finding;
use App\DTO\Output\User\WeeklyOverview\WeeklyOverview;
use App\Helper\Date;
use App\Helper\Trend;
use App\Repository\DMARC\DomainRepository;
use App\Repository\DMARC\FailureReportRepository;
use App\Repository\DMARC\ReportRepository;
use App\Repository\TLS\TlsReportRepository;
use App\Service\Intake\IntakeAddresses;
use App\Service\Intake\IntakeStatus;
use App\Service\Platform\PlatformSettingsProvider;
use App\Service\User\DMARC\WeeklyOverviewProvider;

final readonly class DashboardMetricsProvider
{
    /** How many domains, IPs or reasons the TLS and failure report cards list. */
    private const int DOMAIN_LIMIT = 5;

    /**
     * The policy a domain counts under when senders applied more than one to
     * it: the strongest of them. Any other value is a policy type unknown to
     * RFC 8460, put with no-policy-found.
     */
    private const array POLICY_STRENGTH = ['tlsa' => 2, 'sts' => 1, 'no-policy-found' => 0];

    public function __construct(
        private ReportRepository $reportRepository,
        private DomainRepository $domainRepository,
        private TlsReportRepository $tlsReportRepository,
        private FailureReportRepository $failureReportRepository,
        private WeeklyOverviewProvider $overviewProvider,
        private IntakeStatus $intakeStatus,
        private IntakeAddresses $intakeAddresses,
        private PlatformSettingsProvider $settings,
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

        $overview = $this->overviewProvider->provideFor($currentPeriod, $previousPeriod);
        $failedDelivered = self::failedDelivered($this->reportRepository->getTrafficByDomain($currentPeriod));
        $previousFailedDelivered = self::failedDelivered($this->reportRepository->getTrafficByDomain($previousPeriod));
        $tlsReportCount = $this->tlsReportRepository->countBeganBetween(...self::bounds($currentPeriod));
        $previousTlsReportCount = $this->tlsReportRepository->countBeganBetween(...self::bounds($previousPeriod));
        $failureReports = $this->failureReports($currentPeriod, $previousPeriod);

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
            failureReports: $failureReports,
            period: $this->period($currentPeriod, $previousPeriod),
            reports: [
                'aggregate' => ['count' => $reportCount, 'trend' => Trend::calculate((float) $reportCount, (float) $previousReportCount)],
                'tls' => ['count' => $tlsReportCount, 'trend' => Trend::calculate((float) $tlsReportCount, (float) $previousTlsReportCount)],
                'failure' => ['count' => $failureReports['count'], 'trend' => $failureReports['trend']],
            ],
            failedDeliveredCount: $failedDelivered,
            failedDeliveredTrend: Trend::calculate((float) $failedDelivered, (float) $previousFailedDelivered),
            failedDeliveredCountByDate: $this->reportRepository->getFailedDeliveredCountByDate($currentPeriod),
            attention: self::attention($overview),
            domains: array_map(self::domain(...), $overview->domains),
            intake: $this->intake(),
        );
    }

    /**
     * @param list<array{domain: string, messages: int, passed: int, failedDelivered: int, blocked: int}> $rows
     */
    private static function failedDelivered(array $rows): int
    {
        return array_sum(array_column($rows, 'failedDelivered'));
    }

    /**
     * @return array{start: string, end: string, previousStart: string, previousEnd: string, comparable: bool}
     */
    private function period(\DatePeriod $currentPeriod, \DatePeriod $previousPeriod): array
    {
        [$start, $end] = self::bounds($currentPeriod);
        [$previousStart, $previousEnd] = self::bounds($previousPeriod);
        $retentionDays = $this->settings->reportRetentionDays();
        // Reports go once they are older than the retention window, so a
        // period that reaches further back is missing some of its reports.
        $kept = $retentionDays <= 0
            || $previousStart >= new \DateTimeImmutable('today', new \DateTimeZone('UTC'))->modify(sprintf('-%d days', $retentionDays));

        return [
            'start' => $start->format('Y-m-d'),
            'end' => $end->modify('-1 day')->format('Y-m-d'),
            'previousStart' => $previousStart->format('Y-m-d'),
            'previousEnd' => $previousEnd->modify('-1 day')->format('Y-m-d'),
            'comparable' => $kept,
        ];
    }

    /**
     * @return array{domains: list<string>, findings: list<array<string, mixed>>}
     */
    private static function attention(WeeklyOverview $overview): array
    {
        return [
            'domains' => array_map(static fn (DomainSummary $domain): string => $domain->domain, $overview->domainsNeedingAttention()),
            'findings' => array_map(static fn (Finding $finding): array => [
                'type' => $finding->type->value,
                'domain' => $finding->domain->domain,
                'domainId' => $finding->domain->domainId,
                'policy' => $finding->domain->policyLabel(),
                'enforced' => $finding->domain->isEnforced(),
                'messages' => $finding->messages,
                'delivered' => $finding->delivered,
                'quarantined' => $finding->quarantined,
                'rejected' => $finding->rejected,
                'sourceCount' => $finding->sourceCount,
                'topSource' => null === $finding->topSource ? null : [
                    'ip' => $finding->topSource->ip,
                    'orgName' => $finding->topSource->orgName,
                    'orgCountry' => $finding->topSource->orgCountry,
                    'messages' => $finding->topSource->messages,
                ],
                'signingDomain' => $finding->signingDomain,
            ], $overview->findings),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function domain(DomainSummary $domain): array
    {
        return [
            'domain' => $domain->domain,
            'domainId' => $domain->domainId,
            'policy' => $domain->policyLabel(),
            'previousPolicy' => $domain->previousPolicyLabel(),
            'isNew' => $domain->isNew,
            'needsAttention' => $domain->needsAttention,
            'messages' => $domain->traffic->messages,
            'passRate' => $domain->traffic->passRate(),
            'failedDelivered' => $domain->traffic->failedDelivered,
            'blocked' => $domain->traffic->blocked,
            'previousMessages' => $domain->previousTraffic?->messages,
            'passRateChangePoints' => $domain->passRateChangePoints(),
        ];
    }

    /**
     * @return array{reportAddress: ?string, lastReceived: array{aggregate: ?string, tls: ?string, failure: ?string}, mailboxes: list<array{name: string, failing: bool, consecutiveFailures: int, lastSuccessAt: ?string}>}
     */
    private function intake(): array
    {
        return [
            'reportAddress' => $this->intakeAddresses->primary(),
            'lastReceived' => array_map(
                static fn (?\DateTimeImmutable $at): ?string => $at?->format(\DATE_ATOM),
                $this->intakeStatus->lastReceived(),
            ),
            'mailboxes' => array_map(static fn (array $mailbox): array => [
                'name' => $mailbox['name'],
                'failing' => $mailbox['failing'],
                'consecutiveFailures' => $mailbox['consecutiveFailures'],
                'lastSuccessAt' => $mailbox['lastSuccessAt']?->format(\DATE_ATOM),
            ], $this->intakeStatus->mailboxes()),
        ];
    }

    /**
     * Sessions in the SMTP TLS reports, and the domains with the most failed
     * ones, then the most sessions.
     *
     * @return array{successfulSessions: int, failedSessions: int, failedTrend: float, domains: list<array{domain: string, successfulSessions: int, failedSessions: int}>, failureReasons: list<array{resultType: ?string, sessions: int}>, policies: array{types: list<array{policyType: string, domains: int, sessions: int}>, withoutPolicy: list<array{domain: string, sessions: int}>, withoutPolicyCount: int}}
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
            'failureReasons' => self::ranked(
                $this->tlsReportRepository->getFailedSessionsByResultType($from, $to),
                static fn (?string $type, int $sessions): array => ['resultType' => $type, 'sessions' => $sessions],
            ),
            'policies' => self::policies($this->tlsReportRepository->getSessionsByDomainAndPolicyType($from, $to)),
        ];
    }

    /**
     * How many domains senders found an MTA-STS or DANE policy for, each domain
     * once under the strongest policy applied to it, and the domains no sender
     * found one for, the most sessions first.
     *
     * @param list<array{domain: string, policyType: string, sessions: int}> $rows
     *
     * @return array{types: list<array{policyType: string, domains: int, sessions: int}>, withoutPolicy: list<array{domain: string, sessions: int}>, withoutPolicyCount: int}
     */
    private static function policies(array $rows): array
    {
        $domains = [];
        foreach ($rows as $row) {
            $type = array_key_exists($row['policyType'], self::POLICY_STRENGTH) ? $row['policyType'] : 'no-policy-found';
            $domain = $domains[$row['domain']] ?? ['policyType' => $type, 'sessions' => 0];
            if (self::POLICY_STRENGTH[$type] > self::POLICY_STRENGTH[$domain['policyType']]) {
                $domain['policyType'] = $type;
            }
            $domain['sessions'] += $row['sessions'];
            $domains[$row['domain']] = $domain;
        }

        $types = [];
        $withoutPolicy = [];
        foreach ($domains as $name => $domain) {
            $type = $domain['policyType'];
            $types[$type] ??= ['policyType' => $type, 'domains' => 0, 'sessions' => 0];
            ++$types[$type]['domains'];
            $types[$type]['sessions'] += $domain['sessions'];
            if ('no-policy-found' === $type) {
                $withoutPolicy[] = ['domain' => (string) $name, 'sessions' => $domain['sessions']];
            }
        }
        uksort($types, static fn (string $a, string $b): int => self::POLICY_STRENGTH[$b] <=> self::POLICY_STRENGTH[$a]);
        usort($withoutPolicy, static fn (array $a, array $b): int => [$b['sessions'], $a['domain']] <=> [$a['sessions'], $b['domain']]);

        return [
            'types' => array_values($types),
            'withoutPolicy' => array_slice($withoutPolicy, 0, self::DOMAIN_LIMIT),
            'withoutPolicyCount' => count($withoutPolicy),
        ];
    }

    /**
     * Counts keyed by a name, the most first, then by name; '' becomes null.
     *
     * @template T of array
     *
     * @param array<array-key, int>     $counts
     * @param \Closure(?string, int): T $row
     *
     * @return list<T>
     */
    private static function ranked(array $counts, \Closure $row): array
    {
        $ranked = [];
        foreach ($counts as $name => $count) {
            // Array keys made of digits turn into integers, hence the cast.
            $ranked[] = ['name' => (string) $name, 'count' => $count];
        }
        usort($ranked, static fn (array $a, array $b): int => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return array_map(static fn (array $item): array => $row('' === $item['name'] ? null : $item['name'], $item['count']), $ranked);
    }

    /**
     * The failure reports that arrived, and the domains with the most.
     *
     * @return array{count: int, trend: float, domains: list<array{domain: null|string, count: int}>, authFailures: list<array{authFailure: ?string, count: int}>, sources: list<array{ip: string, count: int, domains: int, orgName: ?string, orgCountry: ?string, orgAbuseEmail: ?string, orgTechEmail: ?string, hostname: ?string, hostnameVerified: bool, service: ?string}>}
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

        $sources = $this->failureReportRepository->getTopSourceIps($from, $to, self::DOMAIN_LIMIT);
        $info = $this->reportRepository->getSourceInfoByIps($currentPeriod, array_column($sources, 'ip'));

        return [
            'count' => $count,
            'trend' => Trend::calculate((float) $count, (float) $previousCount),
            'domains' => $domains,
            'authFailures' => self::ranked(
                $this->failureReportRepository->countByAuthFailure($from, $to),
                static fn (?string $authFailure, int $reports): array => ['authFailure' => $authFailure, 'count' => $reports],
            ),
            'sources' => array_map(static fn (array $source): array => [
                ...$source,
                ...($info[$source['ip']] ?? ['orgName' => null, 'orgCountry' => null, 'orgAbuseEmail' => null, 'orgTechEmail' => null, 'hostname' => null, 'hostnameVerified' => false, 'service' => null]),
            ], $sources),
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
