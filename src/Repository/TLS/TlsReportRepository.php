<?php

declare(strict_types=1);

namespace App\Repository\TLS;

use App\DTO\Input\Common\Pagination;
use App\Entity\TLS\TlsReport;
use App\Entity\TLS\TlsReportPolicy;
use App\Repository\PaginationAwareTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
}
