<?php

declare(strict_types=1);

namespace App\Repository\DMARC;

use App\DTO\Input\Common\Pagination;
use App\Entity\DMARC\Report;
use App\Entity\DMARC\ReportRecord;
use App\Entity\Email\Email;
use App\Enum\DMARC\DispositionType;
use App\Enum\DMARC\DKIMAlign;
use App\Enum\DMARC\SPFAlign;
use App\Enum\DMARC\SPFResult;
use App\Repository\PaginationAwareTrait;
use App\Service\IpLookup\SendingServices;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Report>
 */
class ReportRepository extends ServiceEntityRepository
{
    use PaginationAwareTrait;

    /**
     * A source's reverse DNS name and whether it resolves back, for a query
     * grouped by source; sourceName() adds the sending service. A confirmed
     * name is taken apart from the others, so that it is never shown with a
     * name that was not confirmed.
     */
    private const array SOURCE_NAME_SELECTS = [
        "MAX(CASE WHEN rr.sourceIpInfo.hostnameVerified = true THEN rr.sourceIpInfo.hostname ELSE '' END) AS verifiedHostname",
        'MAX(rr.sourceIpInfo.hostname) AS hostname',
    ];

    // A report belongs to the period it begins in, the same day the charts
    // put it on. Reports do not all run midnight to midnight UTC, and one
    // that crosses the end of a period is still counted, once.

    /** A report longer than this is counted on the day it begins. */
    private const int MAX_SPREAD_DAYS = 31;

    // DQL condition of a record that passed DMARC: aligned on DKIM or on SPF.
    // Needs the parameters createRecordsInPeriodQueryBuilder() sets.
    private const string ALIGNED = 'rr.dkimAlign = :dkimPass OR rr.spfAlign = :spfPass';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Report::class);
    }

    public function getReportsPaginated(Pagination $pagination): Paginator
    {
        $queryBuilder = $this->createQueryBuilder('r')
            ->where('r.isProcessed = true')
        ;

        return $this->paginate($pagination, $queryBuilder);
    }

    /**
     * The processed reports the listing's filters select, in the order they
     * began, a chunk at a time, for an export that does not hold them all in
     * memory.
     *
     * @return \Generator<int, list<Uuid>>
     */
    public function iterateFilteredReportIds(Pagination $pagination, int $chunkSize = 200): \Generator
    {
        $lastBegin = null;
        $lastId = null;
        do {
            $queryBuilder = $this->createQueryBuilder('r')
                ->select('r.id AS id', 'r.beginDate AS begin')
                ->where('r.isProcessed = true')
                ->orderBy('r.beginDate', 'ASC')
                ->addOrderBy('r.id', 'ASC')
                ->setMaxResults($chunkSize)
            ;
            $this->applyFilters($pagination, $queryBuilder);
            // Keyset paging: the next chunk starts after the last report.
            if (null !== $lastBegin) {
                $queryBuilder
                    ->andWhere('r.beginDate > :lastBegin OR (r.beginDate = :lastBegin AND r.id > :lastId)')
                    ->setParameter('lastBegin', $lastBegin)
                    ->setParameter('lastId', $lastId, UuidType::NAME)
                ;
            }

            /** @var list<array{id: Uuid, begin: \DateTimeImmutable}> $rows */
            $rows = $queryBuilder->getQuery()->getArrayResult();
            if ([] === $rows) {
                return;
            }

            yield array_map(static fn (array $row): Uuid => $row['id'], $rows);

            $last = $rows[array_key_last($rows)];
            $lastBegin = $last['begin'];
            $lastId = $last['id'];
        } while (count($rows) === $chunkSize);
    }

    public function deleteReportsOlderThan(\DateTimeImmutable $threshold): int
    {
        $subQueryBuilder = $this->createQueryBuilder('r_sub');
        $subQueryBuilder
            ->select('r_sub.id')
            ->join('r_sub.email', 'em_sub')
            ->andWhere('em_sub.createdAt < :threshold')
        ;

        $queryBuilder = $this->createQueryBuilder('r');
        $queryBuilder
            ->delete()
            ->andWhere($queryBuilder->expr()->in('r.id', $subQueryBuilder->getDQL()))
            ->setParameter('threshold', $threshold)
        ;

        return $queryBuilder->getQuery()->execute();
    }

    /**
     * Deletes every report about the domain, with its records and the email
     * it came in. Runs as bulk queries, so a domain with years of reports
     * is not loaded into memory.
     *
     * @return int the number of reports deleted
     */
    public function deleteReportsForDomain(string $domain): int
    {
        $entityManager = $this->getEntityManager();

        $reportCount = (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.domain = :domain')
            ->setParameter('domain', $domain)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        $entityManager->createQuery(sprintf(
            'DELETE FROM %s rr WHERE rr.report IN (SELECT r.id FROM %s r WHERE r.domain = :domain)',
            ReportRecord::class,
            Report::class,
        ))->setParameter('domain', $domain)->execute();

        $entityManager->createQuery(sprintf(
            'DELETE FROM %s e WHERE e.id IN (SELECT IDENTITY(r.email) FROM %s r WHERE r.domain = :domain)',
            Email::class,
            Report::class,
        ))->setParameter('domain', $domain)->execute();

        // Reports whose email is already gone, and every report where the
        // database does not cascade the email's deletion to it.
        $this->createQueryBuilder('r')
            ->delete()
            ->andWhere('r.domain = :domain')
            ->setParameter('domain', $domain)
            ->getQuery()
            ->execute()
        ;

        return $reportCount;
    }

    /**
     * @param list<string> $reportIds
     *
     * @return list<Report>
     */
    public function getReportsByIds(array $reportIds): array
    {
        if ([] === $reportIds) {
            return [];
        }

        $reports = [];
        foreach ($reportIds as $reportId) {
            $report = $this->createQueryBuilder('r')
                ->andWhere('r.id = :reportId')
                ->setParameter('reportId', Uuid::fromString($reportId), UuidType::NAME)
                ->getQuery()
                ->getOneOrNullResult()
            ;

            if ($report instanceof Report) {
                $reports[] = $report;
            }
        }

        return $reports;
    }

    public function getUnprocessedReportIds(?int $limit = null): array
    {
        $queryBuilder = $this->createQueryBuilder('r')
            ->select('r.id')
            ->andWhere('r.isProcessed = false')
        ;

        if (null !== $limit) {
            $queryBuilder->setMaxResults($limit);
        }

        return $queryBuilder->getQuery()->getSingleColumnResult();
    }

    public function getReportCountInDatePeriod(\DatePeriod $period): int
    {
        $queryBuilder = $this->createQueryBuilder('r');
        $queryBuilder
            ->select('COUNT(r)')
            ->where('r.beginDate >= :startDate')
            ->andWhere('r.beginDate < :endDate')
            ->andWhere('r.isProcessed = true')
            ->setParameter('startDate', $period->getStartDate())
            ->setParameter('endDate', $period->getEndDate())
        ;

        try {
            return (int) $queryBuilder->getQuery()->getSingleScalarResult();
        } catch (NoResultException) {
            return 0;
        }
    }

    public function getSumCountInDatePeriod(\DatePeriod $period): int
    {
        $queryBuilder = $this->createQueryBuilder('r');
        $queryBuilder
            ->select('SUM(r.sumCount)')
            ->where('r.beginDate >= :startDate')
            ->andWhere('r.beginDate < :endDate')
            ->andWhere('r.isProcessed = true')
            ->setParameter('startDate', $period->getStartDate())
            ->setParameter('endDate', $period->getEndDate())
        ;

        try {
            return (int) $queryBuilder->getQuery()->getSingleScalarResult();
        } catch (NoResultException) {
            return 0;
        }
    }

    /**
     * Share of messages that passed DMARC, that is, whose DKIM or SPF result
     * was aligned with the domain. Weighted by message count, so a row that
     * stands for a thousand messages counts a thousand times.
     */
    public function getPassRate(\DatePeriod $period): float
    {
        $queryBuilder = $this->createRecordsInPeriodQueryBuilder($period)
            ->select(
                'SUM(rr.count) AS messages',
                'SUM(CASE WHEN '.self::ALIGNED.' THEN rr.count ELSE 0 END) AS passed',
            )
        ;

        /** @var array{messages: null|int|string, passed: null|int|string} $result */
        $result = $queryBuilder->getQuery()->getSingleResult();
        $messages = (int) $result['messages'];

        return $messages > 0
            ? (int) $result['passed'] / $messages
            : 0.0;
    }

    /**
     * Message counts per domain: all of them, the ones that passed DMARC, the
     * ones that failed it and were delivered anyway, and the ones a receiver
     * rejected or quarantined. Domains are lower-cased, because reporters do
     * not agree on how to spell them.
     *
     * @return list<array{domain: string, messages: int, passed: int, failedDelivered: int, blocked: int}>
     */
    public function getTrafficByDomain(\DatePeriod $period): array
    {
        $queryBuilder = $this->createRecordsInPeriodQueryBuilder($period)
            ->select(
                'LOWER(r.domain) AS domain',
                'SUM(rr.count) AS messages',
                'SUM(CASE WHEN '.self::ALIGNED.' THEN rr.count ELSE 0 END) AS passed',
                'SUM(CASE WHEN NOT ('.self::ALIGNED.') AND rr.disposition = :delivered THEN rr.count ELSE 0 END) AS failedDelivered',
                'SUM(CASE WHEN rr.disposition = :quarantine OR rr.disposition = :reject THEN rr.count ELSE 0 END) AS blocked',
            )
            ->andWhere('r.domain IS NOT NULL')
            ->groupBy('domain')
            ->orderBy('messages', 'DESC')
            ->setParameter('delivered', DispositionType::NONE->value)
            ->setParameter('quarantine', DispositionType::QUARANTINE->value)
            ->setParameter('reject', DispositionType::REJECT->value)
        ;

        return array_map(
            static fn (array $row): array => [
                'domain' => (string) $row['domain'],
                'messages' => (int) $row['messages'],
                'passed' => (int) $row['passed'],
                'failedDelivered' => (int) $row['failedDelivered'],
                'blocked' => (int) $row['blocked'],
            ],
            $queryBuilder->getQuery()->getArrayResult(),
        );
    }

    /**
     * The p=, pct= and sp= policy each domain published in its latest report
     * of the period, keyed by the lower-cased domain. A policy the report did
     * not state in a known form is left out.
     *
     * @return array<string, array{policy: string, percent: ?int, subdomainPolicy: ?string}>
     */
    public function getLatestPolicyByDomain(\DatePeriod $period): array
    {
        $queryBuilder = $this->createQueryBuilder('r')
            ->select('LOWER(r.domain) AS domain', 'r.pPolicy AS policy', 'r.pctPolicy AS percent', 'r.spPolicy AS subdomainPolicy')
            ->join('r.email', 'em')
            ->where('r.beginDate >= :startDate')
            ->andWhere('r.beginDate < :endDate')
            ->andWhere('r.isProcessed = true')
            ->andWhere('r.domain IS NOT NULL')
            ->andWhere('r.pPolicy IS NOT NULL')
            ->orderBy('r.endDate', 'DESC')
            // Reports for the same day end together; the one received last wins.
            ->addOrderBy('em.createdAt', 'DESC')
            ->setParameter('startDate', $period->getStartDate())
            ->setParameter('endDate', $period->getEndDate())
        ;

        $policies = [];
        foreach ($queryBuilder->getQuery()->getArrayResult() as $row) {
            $domain = (string) $row['domain'];
            $policy = $row['policy'];
            $policy = $policy instanceof DispositionType ? $policy : DispositionType::tryFrom((string) $policy);
            if (isset($policies[$domain]) || null === $policy || DispositionType::UNKNOWN === $policy) {
                continue;
            }

            $subdomainPolicy = $row['subdomainPolicy'];
            $subdomainPolicy = $subdomainPolicy instanceof DispositionType ? $subdomainPolicy : DispositionType::tryFrom((string) $subdomainPolicy);

            $policies[$domain] = [
                'policy' => $policy->value,
                'percent' => null === $row['percent'] ? null : (int) $row['percent'],
                'subdomainPolicy' => null === $subdomainPolicy || DispositionType::UNKNOWN === $subdomainPolicy ? null : $subdomainPolicy->value,
            ];
        }

        return $policies;
    }

    /**
     * Messages that failed DMARC, grouped by domain, source and the results
     * they did get, which tell a sending service from a forger.
     *
     * @return list<array{domain: string, sourceIp: string, orgName: ?string, orgCountry: ?string, dkimAuth: string, dkimDomain: string, spfAuth: string, spfDomain: string, messages: int, delivered: int, quarantined: int, rejected: int}>
     */
    public function getFailingSources(\DatePeriod $period): array
    {
        $queryBuilder = $this->createRecordsInPeriodQueryBuilder($period)
            ->select(
                'LOWER(r.domain) AS domain',
                'rr.sourceIp AS sourceIp',
                'MAX(rr.sourceIpInfo.orgName) AS orgName',
                'MAX(rr.sourceIpInfo.orgCountry) AS orgCountry',
                'rr.dkimAuth AS dkimAuth',
                'rr.dkimDomain AS dkimDomain',
                'rr.spfAuth AS spfAuth',
                'rr.spfDomain AS spfDomain',
                'SUM(rr.count) AS messages',
                'SUM(CASE WHEN rr.disposition = :delivered THEN rr.count ELSE 0 END) AS delivered',
                'SUM(CASE WHEN rr.disposition = :quarantine THEN rr.count ELSE 0 END) AS quarantined',
                'SUM(CASE WHEN rr.disposition = :reject THEN rr.count ELSE 0 END) AS rejected',
            )
            ->andWhere('r.domain IS NOT NULL')
            ->andWhere('NOT ('.self::ALIGNED.')')
            ->groupBy('domain', 'rr.sourceIp', 'rr.dkimAuth', 'rr.dkimDomain', 'rr.spfAuth', 'rr.spfDomain')
            ->orderBy('messages', 'DESC')
            ->setParameter('delivered', DispositionType::NONE->value)
            ->setParameter('quarantine', DispositionType::QUARANTINE->value)
            ->setParameter('reject', DispositionType::REJECT->value)
        ;

        return array_map(
            static function (array $row): array {
                $spfAuth = $row['spfAuth'];

                return [
                    'domain' => (string) $row['domain'],
                    'sourceIp' => (string) $row['sourceIp'],
                    'orgName' => null === $row['orgName'] || '' === $row['orgName'] ? null : (string) $row['orgName'],
                    'orgCountry' => null === $row['orgCountry'] || '' === $row['orgCountry'] ? null : (string) $row['orgCountry'],
                    'dkimAuth' => (string) $row['dkimAuth'],
                    'dkimDomain' => (string) $row['dkimDomain'],
                    'spfAuth' => $spfAuth instanceof SPFResult ? $spfAuth->value : (string) $spfAuth,
                    'spfDomain' => (string) $row['spfDomain'],
                    'messages' => (int) $row['messages'],
                    'delivered' => (int) $row['delivered'],
                    'quarantined' => (int) $row['quarantined'],
                    'rejected' => (int) $row['rejected'],
                ];
            },
            $queryBuilder->getQuery()->getArrayResult(),
        );
    }

    /**
     * The sources that sent mail as one domain, with how much of it passed
     * DMARC, and through which of DKIM and SPF. Passing through neither tells
     * a forger, or a service that still has to be set up, from the rest.
     *
     * @return list<array{sourceIp: string, orgName: ?string, orgCountry: ?string, messages: int, passed: int, dkimAligned: int, spfAligned: int, delivered: int, quarantined: int, rejected: int, dkimDomain: ?string, spfDomain: ?string, hostname: ?string, hostnameVerified: bool, service: ?string}>
     */
    public function getSendersForDomain(string $domain, \DatePeriod $period, int $limit = 50): array
    {
        $queryBuilder = $this->createRecordsInPeriodQueryBuilder($period)
            ->select(
                'rr.sourceIp AS sourceIp',
                'MAX(rr.sourceIpInfo.orgName) AS orgName',
                'MAX(rr.sourceIpInfo.orgCountry) AS orgCountry',
                'SUM(rr.count) AS messages',
                'SUM(CASE WHEN '.self::ALIGNED.' THEN rr.count ELSE 0 END) AS passed',
                'SUM(CASE WHEN rr.dkimAlign = :dkimPass THEN rr.count ELSE 0 END) AS dkimAligned',
                'SUM(CASE WHEN rr.spfAlign = :spfPass THEN rr.count ELSE 0 END) AS spfAligned',
                'SUM(CASE WHEN rr.disposition = :delivered THEN rr.count ELSE 0 END) AS delivered',
                'SUM(CASE WHEN rr.disposition = :quarantine THEN rr.count ELSE 0 END) AS quarantined',
                'SUM(CASE WHEN rr.disposition = :reject THEN rr.count ELSE 0 END) AS rejected',
                'MAX(rr.dkimDomain) AS dkimDomain',
                'MAX(rr.spfDomain) AS spfDomain',
                ...self::SOURCE_NAME_SELECTS,
            )
            ->andWhere('LOWER(r.domain) = :domain')
            ->groupBy('rr.sourceIp')
            ->orderBy('messages', 'DESC')
            ->addOrderBy('rr.sourceIp', 'ASC')
            ->setMaxResults($limit)
            ->setParameter('domain', mb_strtolower($domain))
            ->setParameter('delivered', DispositionType::NONE->value)
            ->setParameter('quarantine', DispositionType::QUARANTINE->value)
            ->setParameter('reject', DispositionType::REJECT->value)
        ;

        return array_map(
            static fn (array $row): array => [
                'sourceIp' => (string) $row['sourceIp'],
                'orgName' => null === $row['orgName'] || '' === $row['orgName'] ? null : (string) $row['orgName'],
                'orgCountry' => null === $row['orgCountry'] || '' === $row['orgCountry'] ? null : (string) $row['orgCountry'],
                'messages' => (int) $row['messages'],
                'passed' => (int) $row['passed'],
                'dkimAligned' => (int) $row['dkimAligned'],
                'spfAligned' => (int) $row['spfAligned'],
                'delivered' => (int) $row['delivered'],
                'quarantined' => (int) $row['quarantined'],
                'rejected' => (int) $row['rejected'],
                'dkimDomain' => null === $row['dkimDomain'] || '' === $row['dkimDomain'] ? null : (string) $row['dkimDomain'],
                'spfDomain' => null === $row['spfDomain'] || '' === $row['spfDomain'] ? null : (string) $row['spfDomain'],
                ...self::sourceName($row),
            ],
            $queryBuilder->getQuery()->getArrayResult(),
        );
    }

    /**
     * When each domain was first reported on, by the start of
     * its earliest report still kept, keyed by the lower-cased domain.
     *
     * @return array<string, \DateTimeImmutable>
     */
    public function getFirstReportDateByDomain(): array
    {
        $queryBuilder = $this->createQueryBuilder('r')
            ->select('LOWER(r.domain) AS domain', 'MIN(r.beginDate) AS firstReport')
            ->where('r.isProcessed = true')
            ->andWhere('r.domain IS NOT NULL')
            ->groupBy('domain')
        ;

        $dates = [];
        foreach ($queryBuilder->getQuery()->getArrayResult() as $row) {
            if (null !== $row['firstReport']) {
                $dates[(string) $row['domain']] = new \DateTimeImmutable((string) $row['firstReport'], new \DateTimeZone('UTC'));
            }
        }

        return $dates;
    }

    public function getThreatCount(\DatePeriod $period): int
    {
        $subQueryBuilder = $this->createQueryBuilder('r');
        $subQueryBuilder
            ->select('r.id')
            ->where('r.beginDate >= :startDate')
            ->andWhere('r.beginDate < :endDate')
            ->andWhere('r.isProcessed = true')
        ;

        $someDpRecordsQueryBuilder = $this->getEntityManager()->createQueryBuilder();
        $someDpRecordsQueryBuilder
            ->select('SUM(rr.count)')
            ->from(ReportRecord::class, 'rr')
            ->where($someDpRecordsQueryBuilder->expr()->in('rr.report', $subQueryBuilder->getDQL()))
            ->andWhere('rr.disposition != :disposition')
            ->setParameter('disposition', DispositionType::NONE->value)
            ->setParameter('startDate', $period->getStartDate())
            ->setParameter('endDate', $period->getEndDate())
        ;

        try {
            return (int) $someDpRecordsQueryBuilder->getQuery()->getSingleScalarResult();
        } catch (NoResultException) {
            return 0;
        }
    }

    /**
     * Messages by day, for the dashboard's chart. A report of a day or less
     * counts on the day it begins, as everywhere else; a longer one is
     * spread evenly over the days it covers.
     *
     * @return array<string, int>
     */
    public function getMessageCountByDate(\DatePeriod $period): array
    {
        $rows = $this->createQueryBuilder('r')
            ->select('r.beginDate AS begin', 'r.endDate AS end', 'r.sumCount AS cnt')
            ->where('r.beginDate >= :start')
            ->andWhere('r.beginDate < :end')
            ->setParameter('start', self::spreadWindowStart($period)->format('Y-m-d H:i:s'))
            ->setParameter('end', $period->getEndDate()->format('Y-m-d H:i:s'))
            ->getQuery()
            ->getArrayResult()
        ;

        return self::countByDay($period, $rows);
    }

    /**
     * Messages a receiver quarantined or rejected, by day, spread the same
     * way as getMessageCountByDate().
     *
     * @return array<string, int>
     */
    public function getThreatCountByDate(\DatePeriod $period): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('r.beginDate AS begin', 'r.endDate AS end', 'rr.count AS cnt')
            ->from(ReportRecord::class, 'rr')
            ->join('rr.report', 'r')
            ->andWhere('r.beginDate >= :start')
            ->andWhere('r.beginDate < :end')
            ->andWhere('rr.disposition != :dispositions')
            ->setParameter('start', self::spreadWindowStart($period)->format('Y-m-d H:i:s'))
            ->setParameter('end', $period->getEndDate()->format('Y-m-d H:i:s'))
            ->setParameter('dispositions', DispositionType::NONE->value)
            ->getQuery()
            ->getArrayResult()
        ;

        return self::countByDay($period, $rows);
    }

    /**
     * Messages that failed DMARC and were delivered all the same, by day,
     * spread the same way as getMessageCountByDate().
     *
     * @return array<string, int>
     */
    public function getFailedDeliveredCountByDate(\DatePeriod $period): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('r.beginDate AS begin', 'r.endDate AS end', 'rr.count AS cnt')
            ->from(ReportRecord::class, 'rr')
            ->join('rr.report', 'r')
            ->andWhere('r.beginDate >= :start')
            ->andWhere('r.beginDate < :end')
            ->andWhere('NOT ('.self::ALIGNED.')')
            ->andWhere('rr.disposition = :delivered')
            ->setParameter('start', self::spreadWindowStart($period)->format('Y-m-d H:i:s'))
            ->setParameter('end', $period->getEndDate()->format('Y-m-d H:i:s'))
            ->setParameter('dkimPass', DKIMAlign::PASS->value)
            ->setParameter('spfPass', SPFAlign::PASS->value)
            ->setParameter('delivered', DispositionType::NONE->value)
            ->getQuery()
            ->getArrayResult()
        ;

        return self::countByDay($period, $rows);
    }

    /**
     * How many days a report covers: one for a report of up to a day, as
     * most reporters send, and its length in whole days, rounded, for a
     * longer one. A date range that makes no sense counts as one day.
     */
    public static function daysCovered(\DateTimeInterface $begin, ?\DateTimeInterface $end): int
    {
        if (null === $end) {
            return 1;
        }

        $days = (int) round(($end->getTimestamp() - $begin->getTimestamp()) / 86400);

        return $days < 1 || $days > self::MAX_SPREAD_DAYS ? 1 : $days;
    }

    /**
     * Share of messages aligned on DKIM, on SPF, and on either (DMARC pass),
     * between 0 and 1, weighted by message count like getPassRate(), so the
     * dashboard's DMARC gauge and pass rate agree.
     *
     * @return list<array{dmarc: float, dkim: float, spf: float}>
     */
    public function getComplianceAverage(\DatePeriod $period): array
    {
        $queryBuilder = $this->createRecordsInPeriodQueryBuilder($period)
            ->select(
                'SUM(rr.count) AS messages',
                'SUM(CASE WHEN '.self::ALIGNED.' THEN rr.count ELSE 0 END) AS dmarc',
                'SUM(CASE WHEN rr.dkimAlign = :dkimPass THEN rr.count ELSE 0 END) AS dkim',
                'SUM(CASE WHEN rr.spfAlign = :spfPass THEN rr.count ELSE 0 END) AS spf',
            )
        ;

        /** @var array{messages: null|int|string, dmarc: null|int|string, dkim: null|int|string, spf: null|int|string} $result */
        $result = $queryBuilder->getQuery()->getSingleResult();
        $messages = (int) $result['messages'];
        $share = static fn (int|string|null $count): float => $messages > 0 ? (int) $count / $messages : 0.0;

        return [[
            'dmarc' => $share($result['dmarc']),
            'dkim' => $share($result['dkim']),
            'spf' => $share($result['spf']),
        ]];
    }

    /**
     * The sources with the most messages that failed DMARC, whatever the
     * receiver then did with them. Under p=none failing mail is delivered,
     * and that is when it most needs to be seen.
     */
    public function getOffendersInDatePeriod(\DatePeriod $period, int $limit = 5): array
    {
        $topOffendingIpsQueryBuilder = $this->createRecordsInPeriodQueryBuilder($period)
            ->select(
                'rr.sourceIp AS sourceIp',
                'SUM(rr.count) AS count',
                'MAX(rr.sourceIpInfo.orgAbuseEmail) AS orgAbuseEmail',
                'MAX(rr.sourceIpInfo.orgCountry) AS orgCountry',
                'MAX(rr.sourceIpInfo.orgName) AS orgName',
                'MAX(rr.sourceIpInfo.orgTechEmail) AS orgTechEmail',
                ...self::SOURCE_NAME_SELECTS,
            )
            ->andWhere('NOT ('.self::ALIGNED.')')
            ->groupBy('rr.sourceIp')
            ->orderBy('count', 'DESC')
            ->setMaxResults($limit)
        ;

        return array_map(
            static fn (array $offender): array => [
                'count' => (int) ($offender['count'] ?? 0),
                'sourceIp' => $offender['sourceIp'] ?? null,
                'sourceIpInfo' => [
                    'orgAbuseEmail' => $offender['orgAbuseEmail'] ?? null,
                    'orgCountry' => $offender['orgCountry'] ?? null,
                    'orgName' => $offender['orgName'] ?? null,
                    'orgTechEmail' => $offender['orgTechEmail'] ?? null,
                    ...self::sourceName($offender),
                ],
            ],
            $topOffendingIpsQueryBuilder->getQuery()->getArrayResult(),
        );
    }

    public function getTopSendersInDatePeriod(\DatePeriod $period, int $limit = 5): array
    {
        $affectedReportsQueryBuilder = $this->createQueryBuilder('r');
        $affectedReportsQueryBuilder
            ->select('r.id')
            ->where('r.beginDate >= :startDate')
            ->andWhere('r.beginDate < :endDate')
            ->andWhere('r.isProcessed = true')
        ;

        $topSendingIpsQueryBuilder = $this->getEntityManager()->createQueryBuilder();
        $topSendingIpsQueryBuilder
            ->select(
                'rr.sourceIp AS sourceIp',
                'SUM(rr.count) AS count',
                'MAX(rr.sourceIpInfo.orgAbuseEmail) AS orgAbuseEmail',
                'MAX(rr.sourceIpInfo.orgCountry) AS orgCountry',
                'MAX(rr.sourceIpInfo.orgName) AS orgName',
                'MAX(rr.sourceIpInfo.orgTechEmail) AS orgTechEmail',
                ...self::SOURCE_NAME_SELECTS,
            )
            ->from(ReportRecord::class, 'rr')
            ->where($topSendingIpsQueryBuilder->expr()->in('rr.report', $affectedReportsQueryBuilder->getDQL()))
            ->groupBy('rr.sourceIp')
            ->orderBy('count', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('startDate', $period->getStartDate())
            ->setParameter('endDate', $period->getEndDate())
        ;

        return array_map(
            static fn (array $sender): array => [
                'count' => (int) ($sender['count'] ?? 0),
                'sourceIp' => $sender['sourceIp'] ?? null,
                'sourceIpInfo' => [
                    'orgAbuseEmail' => $sender['orgAbuseEmail'] ?? null,
                    'orgCountry' => $sender['orgCountry'] ?? null,
                    'orgName' => $sender['orgName'] ?? null,
                    'orgTechEmail' => $sender['orgTechEmail'] ?? null,
                    ...self::sourceName($sender),
                ],
            ],
            $topSendingIpsQueryBuilder->getQuery()->getArrayResult(),
        );
    }

    /**
     * What the aggregate reports of the period know about these IPs: the
     * owner and the name they go by.
     *
     * @param list<string> $ips
     *
     * @return array<string, array{orgName: ?string, orgCountry: ?string, orgAbuseEmail: ?string, orgTechEmail: ?string, hostname: ?string, hostnameVerified: bool, service: ?string}>
     */
    public function getSourceInfoByIps(\DatePeriod $period, array $ips): array
    {
        if ([] === $ips) {
            return [];
        }

        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select(
                'rr.sourceIp AS sourceIp',
                'MAX(rr.sourceIpInfo.orgName) AS orgName',
                'MAX(rr.sourceIpInfo.orgCountry) AS orgCountry',
                'MAX(rr.sourceIpInfo.orgAbuseEmail) AS orgAbuseEmail',
                'MAX(rr.sourceIpInfo.orgTechEmail) AS orgTechEmail',
                ...self::SOURCE_NAME_SELECTS,
            )
            ->from(ReportRecord::class, 'rr')
            ->join('rr.report', 'r')
            ->where('r.beginDate >= :startDate')
            ->andWhere('r.beginDate < :endDate')
            ->andWhere('r.isProcessed = true')
            ->andWhere('rr.sourceIp IN (:ips)')
            ->groupBy('rr.sourceIp')
            ->setParameter('startDate', $period->getStartDate())
            ->setParameter('endDate', $period->getEndDate())
            ->setParameter('ips', $ips)
            ->getQuery()
            ->getArrayResult()
        ;

        $info = [];
        foreach ($rows as $row) {
            $info[(string) $row['sourceIp']] = [
                'orgName' => $row['orgName'] ?? null,
                'orgCountry' => $row['orgCountry'] ?? null,
                'orgAbuseEmail' => $row['orgAbuseEmail'] ?? null,
                'orgTechEmail' => $row['orgTechEmail'] ?? null,
                ...self::sourceName($row),
            ];
        }

        return $info;
    }

    public function getSourceCountryDistributionInDatePeriod(\DatePeriod $period, int $limit = 10): array
    {
        $affectedReportsQueryBuilder = $this->createQueryBuilder('r');
        $affectedReportsQueryBuilder
            ->select('r.id')
            ->where('r.beginDate >= :startDate')
            ->andWhere('r.beginDate < :endDate')
            ->andWhere('r.isProcessed = true')
        ;

        $sourceCountryDistributionQueryBuilder = $this->getEntityManager()->createQueryBuilder();
        $sourceCountryDistributionQueryBuilder
            ->select(
                'rr.sourceIpInfo.orgCountry AS country',
                'SUM(rr.count) AS count',
            )
            ->from(ReportRecord::class, 'rr')
            ->where($sourceCountryDistributionQueryBuilder->expr()->in('rr.report', $affectedReportsQueryBuilder->getDQL()))
            ->andWhere('rr.sourceIpInfo.orgCountry IS NOT NULL')
            ->andWhere('rr.sourceIpInfo.orgCountry != :emptyCountry')
            ->groupBy('rr.sourceIpInfo.orgCountry')
            ->orderBy('count', 'DESC')
            ->addOrderBy('country', 'ASC')
            ->setMaxResults($limit)
            ->setParameter('emptyCountry', '')
            ->setParameter('startDate', $period->getStartDate())
            ->setParameter('endDate', $period->getEndDate())
        ;

        return array_map(
            static fn (array $country): array => [
                'count' => (int) ($country['count'] ?? 0),
                'country' => $country['country'] ?? null,
            ],
            $sourceCountryDistributionQueryBuilder->getQuery()->getArrayResult(),
        );
    }

    public function getTopReportingOrganizationsInDatePeriod(\DatePeriod $period, int $limit = 5): array
    {
        $queryBuilder = $this->createQueryBuilder('r');
        $queryBuilder
            ->select(
                'r.reportingOrganization AS reportingOrganization',
                'COUNT(r.id) AS count',
            )
            ->andWhere('r.beginDate >= :startDate')
            ->andWhere('r.beginDate < :endDate')
            ->andWhere('r.isProcessed = true')
            ->andWhere('r.reportingOrganization IS NOT NULL')
            ->groupBy('r.reportingOrganization')
            ->orderBy('count', 'DESC')
            ->addOrderBy('reportingOrganization', 'ASC')
            ->setMaxResults($limit)
            ->setParameter('startDate', $period->getStartDate())
            ->setParameter('endDate', $period->getEndDate())
        ;

        return array_map(
            static fn (array $organization): array => [
                'count' => (int) ($organization['count'] ?? 0),
                'reportingOrganization' => $organization['reportingOrganization'] ?? null,
            ],
            $queryBuilder->getQuery()->getArrayResult(),
        );
    }

    public function save(Report $report): void
    {
        $this->getEntityManager()->persist($report);
        $this->getEntityManager()->flush();
    }

    public function delete(Report $report): void
    {
        $this->getEntityManager()->remove($report);
        $this->getEntityManager()->flush();
    }

    /**
     * @param list<Report> $reports
     */
    public function deleteMany(array $reports): void
    {
        foreach ($reports as $report) {
            assert($report instanceof Report);
            $this->getEntityManager()->remove($report);
        }

        $this->getEntityManager()->flush();
    }

    /**
     * Reports that began this long before a period can still reach into it.
     */
    private static function spreadWindowStart(\DatePeriod $period): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($period->getStartDate())
            ->setTime(0, 0)
            ->modify(sprintf('-%d days', self::MAX_SPREAD_DAYS - 1))
        ;
    }

    /**
     * @param list<array{begin: \DateTimeInterface, end: null|\DateTimeInterface, cnt: null|int|string}> $rows
     *
     * @return array<string, int>
     */
    private static function countByDay(\DatePeriod $period, array $rows): array
    {
        $results = [];
        foreach ($period as $date) {
            $results[$date->format('Y-m-d')] = 0;
        }

        foreach ($rows as $row) {
            $count = (int) $row['cnt'];
            $days = self::daysCovered($row['begin'], $row['end']);
            $day = \DateTimeImmutable::createFromInterface($row['begin']);
            // Whole messages: the first days take the remainder.
            for ($i = 0; $i < $days; ++$i) {
                $key = $day->modify(sprintf('+%d days', $i))->format('Y-m-d');
                if (isset($results[$key])) {
                    $results[$key] += intdiv($count, $days) + ($i < $count % $days ? 1 : 0);
                }
            }
        }

        return $results;
    }

    /**
     * Report records of the processed reports in the period, aliased
     * rr, with r for the report. Sets the parameters ALIGNED needs.
     */
    private function createRecordsInPeriodQueryBuilder(\DatePeriod $period): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->from(ReportRecord::class, 'rr')
            ->join('rr.report', 'r')
            ->where('r.beginDate >= :startDate')
            ->andWhere('r.beginDate < :endDate')
            ->andWhere('r.isProcessed = true')
            ->setParameter('dkimPass', DKIMAlign::PASS->value)
            ->setParameter('spfPass', SPFAlign::PASS->value)
            ->setParameter('startDate', $period->getStartDate())
            ->setParameter('endDate', $period->getEndDate())
        ;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{hostname: ?string, hostnameVerified: bool, service: ?string}
     */
    private static function sourceName(array $row): array
    {
        $verified = is_string($row['verifiedHostname'] ?? null) && '' !== $row['verifiedHostname'] ? $row['verifiedHostname'] : null;
        if (null !== $verified) {
            return [
                'hostname' => $verified,
                'hostnameVerified' => true,
                'service' => SendingServices::byHostname($verified),
            ];
        }

        return [
            'hostname' => is_string($row['hostname'] ?? null) && '' !== $row['hostname'] ? $row['hostname'] : null,
            'hostnameVerified' => false,
            'service' => null,
        ];
    }
}
