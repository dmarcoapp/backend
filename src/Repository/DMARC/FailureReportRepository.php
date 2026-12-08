<?php

declare(strict_types=1);

namespace App\Repository\DMARC;

use App\DTO\Input\Common\Pagination;
use App\Entity\DMARC\FailureReport;
use App\Repository\PaginationAwareTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<FailureReport>
 */
class FailureReportRepository extends ServiceEntityRepository
{
    use PaginationAwareTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FailureReport::class);
    }

    public function getReportsPaginated(Pagination $pagination): Paginator
    {
        return $this->paginate($pagination, $this->createQueryBuilder('f'));
    }

    /**
     * The reports the listing's filters select, in the order they arrived,
     * a chunk at a time.
     *
     * @return \Generator<int, list<Uuid>>
     */
    public function iterateFilteredReportIds(Pagination $pagination, int $chunkSize = 200): \Generator
    {
        return $this->iterateFilteredIds($pagination, $this->createQueryBuilder('f'), 'receivedAt', $chunkSize);
    }

    public function countReceivedBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->where('f.receivedAt >= :from AND f.receivedAt < :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<FailureReport>
     */
    public function getReportsByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return array_values($this->findBy(['id' => array_map(static fn (string $id): Uuid => Uuid::fromString($id), $ids)]));
    }

    /**
     * Failure reports received in the period, by the domain they are about.
     *
     * @return array<string, int>
     */
    public function countByDomain(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->createQueryBuilder('f')
            ->select("COALESCE(f.reportedDomain, '') AS domain", 'COUNT(f.id) AS reports')
            ->where('f.receivedAt >= :from AND f.receivedAt < :to')
            ->groupBy('domain')
            ->orderBy('domain', 'ASC')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getArrayResult()
        ;

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['domain']] = (int) $row['reports'];
        }

        return $counts;
    }

    public function deleteReportsReceivedBefore(\DateTimeImmutable $threshold): int
    {
        return (int) $this->createQueryBuilder('f')
            ->delete()
            ->where('f.receivedAt < :threshold')
            ->setParameter('threshold', $threshold)
            ->getQuery()
            ->execute()
        ;
    }

    public function save(FailureReport $report): void
    {
        $this->getEntityManager()->persist($report);
        $this->getEntityManager()->flush();
    }

    /**
     * @param list<FailureReport> $reports
     */
    public function deleteMany(array $reports): void
    {
        foreach ($reports as $report) {
            $this->getEntityManager()->remove($report);
        }
        $this->getEntityManager()->flush();
    }
}
