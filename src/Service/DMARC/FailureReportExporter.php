<?php

declare(strict_types=1);

namespace App\Service\DMARC;

use App\DTO\Input\Common\Pagination;
use App\Entity\DMARC\FailureReport;
use App\Helper\Export;
use App\Repository\DMARC\FailureReportRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * Writes the DMARC failure reports a listing's filters select, one row per
 * report, as CSV or JSON. The headers and the body of the message that
 * failed are left out: the report's own download has them.
 */
final readonly class FailureReportExporter
{
    /** The columns of a CSV export, and the keys of a JSON one. */
    public const array COLUMNS = [
        'receivedAt',
        'arrivalDate',
        'reportedDomain',
        'authFailure',
        'sourceIp',
        'originalFrom',
        'originalMailFrom',
        'originalRcptTo',
        'originalSubject',
        'deliveryResult',
        'reportedBy',
        'userAgent',
    ];

    public function __construct(
        private FailureReportRepository $repository,
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * @param resource $stream
     */
    public function writeCsv(Pagination $pagination, $stream): void
    {
        Export::writeCsv($stream, self::COLUMNS, $this->rows($pagination));
    }

    /**
     * @param resource $stream
     */
    public function writeJson(Pagination $pagination, $stream): void
    {
        Export::writeJson($stream, $this->rows($pagination));
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    public function rows(Pagination $pagination): \Generator
    {
        foreach ($this->repository->iterateFilteredReportIds($pagination) as $reportIds) {
            $queryBuilder = $this->entityManager->createQueryBuilder()
                ->select(
                    'f.receivedAt',
                    'f.arrivalDate',
                    'f.reportedDomain',
                    'f.authFailure',
                    'f.sourceIp',
                    'f.originalFrom',
                    'f.originalMailFrom',
                    'f.originalRcptTo',
                    'f.originalSubject',
                    'f.deliveryResult',
                    'f.fromAddress AS reportedBy',
                    'f.userAgent',
                )
                ->from(FailureReport::class, 'f')
                ->orderBy('f.receivedAt', 'ASC')
                ->addOrderBy('f.id', 'ASC')
            ;
            $placeholders = [];
            foreach ($reportIds as $i => $reportId) {
                $placeholders[] = ':report'.$i;
                $queryBuilder->setParameter('report'.$i, $reportId, UuidType::NAME);
            }
            $queryBuilder->where(sprintf('f.id IN (%s)', implode(', ', $placeholders)));

            /** @var array<string, mixed> $report */
            foreach ($queryBuilder->getQuery()->getArrayResult() as $report) {
                $row = [];
                foreach (self::COLUMNS as $column) {
                    $row[$column] = Export::value($report[$column] ?? null);
                }

                yield $row;
            }
        }
    }
}
