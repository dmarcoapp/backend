<?php

declare(strict_types=1);

namespace App\Repository\TLS;

use App\DTO\Input\Common\Pagination;
use App\Entity\TLS\TlsReport;
use App\Entity\TLS\TlsReportPolicy;
use App\Repository\PaginationAwareTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<TlsReport>
 */
class TlsReportRepository extends ServiceEntityRepository
{
    use PaginationAwareTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TlsReport::class);
    }

    public function getReportsPaginated(Pagination $pagination): Paginator
    {
        return $this->paginate($pagination, $this->createQueryBuilder('t'));
    }

    /**
     * The reports the listing's filters select, in the order they began,
     * a chunk at a time.
     *
     * @return \Generator<int, list<Uuid>>
     */
    public function iterateFilteredReportIds(Pagination $pagination, int $chunkSize = 200): \Generator
    {
        return $this->iterateFilteredIds($pagination, $this->createQueryBuilder('t'), 'beginDate', $chunkSize);
    }

    /**
     * Sessions over the reports that began in the period, in total.
     *
     * @return array{successful: int, failed: int}
     */
    public function getSessionTotals(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $row = $this->createQueryBuilder('t')
            ->select('COALESCE(SUM(t.successfulSessions), 0) AS successful', 'COALESCE(SUM(t.failedSessions), 0) AS failed')
            ->where('t.beginDate >= :from AND t.beginDate < :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getSingleResult()
        ;

        return ['successful' => (int) $row['successful'], 'failed' => (int) $row['failed']];
    }

    /**
     * Reports that began in the period.
     */
    public function countBeganBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.beginDate >= :from AND t.beginDate < :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    public function lastReceivedAt(): ?\DateTimeImmutable
    {
        return self::toDate($this->createQueryBuilder('t')->select('MAX(t.receivedAt)')->getQuery()->getSingleScalarResult());
    }

    public function findOneByOrigin(string $organizationName, string $reportId): ?TlsReport
    {
        return $this->findOneBy(['organizationName' => $organizationName, 'reportId' => $reportId]);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<TlsReport>
     */
    public function getReportsByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return array_values($this->findBy(['id' => array_map(static fn (string $id): Uuid => Uuid::fromString($id), $ids)]));
    }

    /**
     * Sessions by policy domain, over the reports that began in the period.
     *
     * @return list<array{domain: string, successful: int, failed: int}>
     */
    public function getSessionsByDomain(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('p.policyDomain AS domain', 'SUM(p.successfulSessions) AS successful', 'SUM(p.failedSessions) AS failed')
            ->from(TlsReportPolicy::class, 'p')
            ->join('p.report', 't')
            ->where('t.beginDate >= :from AND t.beginDate < :to')
            ->groupBy('p.policyDomain')
            ->orderBy('p.policyDomain', 'ASC')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(static fn (array $row): array => [
            'domain' => (string) $row['domain'],
            'successful' => (int) $row['successful'],
            'failed' => (int) $row['failed'],
        ], $rows);
    }

    /**
     * Sessions by policy domain and the policy the sender applied to it
     * (sts, tlsa or no-policy-found), over the reports that began in the period.
     *
     * @return list<array{domain: string, policyType: string, sessions: int}>
     */
    public function getSessionsByDomainAndPolicyType(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('p.policyDomain AS domain', 'p.policyType AS policyType', 'SUM(p.successfulSessions) + SUM(p.failedSessions) AS sessions')
            ->from(TlsReportPolicy::class, 'p')
            ->join('p.report', 't')
            ->where('t.beginDate >= :from AND t.beginDate < :to')
            ->groupBy('p.policyDomain', 'p.policyType')
            ->orderBy('p.policyDomain', 'ASC')
            ->addOrderBy('p.policyType', 'ASC')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(static fn (array $row): array => [
            'domain' => (string) $row['domain'],
            'policyType' => (string) $row['policyType'],
            'sessions' => (int) $row['sessions'],
        ], $rows);
    }

    /**
     * Failed sessions by the result type the reporters gave for them
     * (certificate-expired, starttls-not-supported...), over the reports that
     * began in the period. A failure without a result type counts as null.
     *
     * @return array<string, int> failed sessions by result type, '' for none given
     */
    public function getFailedSessionsByResultType(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        // The details are JSON, summed here rather than in SQL so that it
        // works the same on every database.
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('p.failureDetails AS details', 'p.failedSessions AS failed')
            ->from(TlsReportPolicy::class, 'p')
            ->join('p.report', 't')
            ->where('t.beginDate >= :from AND t.beginDate < :to')
            ->andWhere('p.failedSessions > 0')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->toIterable([], AbstractQuery::HYDRATE_ARRAY)
        ;

        $sessions = [];
        foreach ($rows as $row) {
            $failed = (int) $row['failed'];
            $described = 0;
            foreach (is_array($row['details']) ? $row['details'] : [] as $detail) {
                if (!is_array($detail)) {
                    continue;
                }
                $type = is_string($detail['resultType'] ?? null) ? strtolower(trim($detail['resultType'])) : '';
                $count = max(0, (int) ($detail['failedSessionCount'] ?? 0));
                $sessions[$type] = ($sessions[$type] ?? 0) + $count;
                $described += $count;
            }
            // Reporters may leave failures out of the details.
            if ($failed > $described) {
                $sessions[''] = ($sessions[''] ?? 0) + $failed - $described;
            }
        }

        return array_filter($sessions, static fn (int $count): bool => $count > 0);
    }

    /**
     * Deletes the reports stored before the threshold, their policies with them.
     */
    public function deleteReportsReceivedBefore(\DateTimeImmutable $threshold): int
    {
        return (int) $this->createQueryBuilder('t')
            ->delete()
            ->where('t.receivedAt < :threshold')
            ->setParameter('threshold', $threshold)
            ->getQuery()
            ->execute()
        ;
    }

    public function save(TlsReport $report): void
    {
        $this->getEntityManager()->persist($report);
        $this->getEntityManager()->flush();
    }

    /**
     * @param list<TlsReport> $reports
     */
    public function deleteMany(array $reports): void
    {
        foreach ($reports as $report) {
            $this->getEntityManager()->remove($report);
        }
        $this->getEntityManager()->flush();
    }

    private static function toDate(mixed $value): ?\DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }

        return new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }
}
