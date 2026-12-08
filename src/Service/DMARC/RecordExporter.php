<?php

declare(strict_types=1);

namespace App\Service\DMARC;

use App\DTO\Input\Common\Pagination;
use App\Entity\DMARC\ReportRecord;
use App\Helper\Export;
use App\Repository\DMARC\ReportRepository;
use App\Service\IpLookup\SendingServices;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * Writes the records of the reports a listing's filters select, one row per
 * record with its report's details, as CSV or JSON. Reports are read a chunk
 * at a time, so an export of years of reports does not fill the memory.
 */
final readonly class RecordExporter
{
    /** The columns of a CSV export, and the keys of a JSON one. */
    public const array COLUMNS = [
        'reportingOrganization',
        'reportId',
        'domain',
        'beginDate',
        'endDate',
        'sourceIp',
        'sourceName',
        'sourceCountry',
        'hostname',
        'hostnameVerified',
        'service',
        'count',
        'disposition',
        'dkimAlignment',
        'spfAlignment',
        'headerFrom',
        'envelopeFrom',
        'envelopeTo',
        'dkimDomain',
        'dkimSelector',
        'dkimResult',
        'spfDomain',
        'spfResult',
        'overrideReasons',
    ];

    public function __construct(
        private ReportRepository $reportRepository,
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * Writes CSV to the stream. A value that a spreadsheet would run as a
     * formula is written with a leading apostrophe.
     *
     * @param resource $stream
     */
    public function writeCsv(Pagination $pagination, $stream): void
    {
        fputcsv($stream, self::COLUMNS, escape: '');
        foreach ($this->rows($pagination) as $row) {
            $row['hostnameVerified'] = $row['hostnameVerified'] ? 'true' : 'false';
            $row['overrideReasons'] = implode('; ', array_map(
                static fn (array $reason): string => trim($reason['type'].(null !== $reason['comment'] ? ': '.$reason['comment'] : '')),
                $row['overrideReasons'],
            ));
            fputcsv($stream, array_map(self::csvCell(...), array_values($row)), escape: '');
        }
    }

    /**
     * Writes a JSON array of records to the stream.
     *
     * @param resource $stream
     */
    public function writeJson(Pagination $pagination, $stream): void
    {
        fwrite($stream, '[');
        $first = true;
        foreach ($this->rows($pagination) as $row) {
            fwrite($stream, ($first ? "\n" : ",\n").json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $first = false;
        }
        fwrite($stream, $first ? "]\n" : "\n]\n");
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    public function rows(Pagination $pagination): \Generator
    {
        foreach ($this->reportRepository->iterateFilteredReportIds($pagination) as $reportIds) {
            $queryBuilder = $this->entityManager->createQueryBuilder()
                ->select(
                    'r.reportingOrganization',
                    'r.reportId',
                    'r.domain',
                    'r.beginDate',
                    'r.endDate',
                    'rr.sourceIp',
                    'rr.sourceIpInfo.orgName AS sourceName',
                    'rr.sourceIpInfo.orgCountry AS sourceCountry',
                    'rr.sourceIpInfo.hostname AS hostname',
                    'rr.sourceIpInfo.hostnameVerified AS hostnameVerified',
                    'rr.count',
                    'rr.disposition',
                    'rr.dkimAlign AS dkimAlignment',
                    'rr.spfAlign AS spfAlignment',
                    'rr.headerFrom',
                    'rr.envelopeFrom',
                    'rr.envelopeTo',
                    'rr.dkimDomain',
                    'rr.dkimSelector',
                    'rr.dkimAuth AS dkimResult',
                    'rr.spfDomain',
                    'rr.spfAuth AS spfResult',
                    'rr.overrideReasons',
                )
                ->from(ReportRecord::class, 'rr')
                ->join('rr.report', 'r')
                ->orderBy('r.beginDate', 'ASC')
                ->addOrderBy('r.id', 'ASC')
                ->addOrderBy('rr.count', 'DESC')
                ->addOrderBy('rr.sourceIp', 'ASC')
            ;
            $placeholders = [];
            foreach ($reportIds as $i => $reportId) {
                $placeholders[] = ':report'.$i;
                $queryBuilder->setParameter('report'.$i, $reportId, UuidType::NAME);
            }
            $queryBuilder->where(sprintf('r.id IN (%s)', implode(', ', $placeholders)));

            foreach ($queryBuilder->getQuery()->getArrayResult() as $record) {
                yield self::row($record);
            }
        }
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    private static function row(array $record): array
    {
        $row = [];
        foreach (self::COLUMNS as $column) {
            $value = $record[$column] ?? null;
            $row[$column] = match (true) {
                $value instanceof \BackedEnum => $value->value,
                $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                default => $value,
            };
        }
        $row['hostnameVerified'] = (bool) $row['hostnameVerified'];
        $row['service'] = $row['hostnameVerified'] && is_string($row['hostname']) ? SendingServices::byHostname($row['hostname']) : null;
        $row['count'] = (int) $row['count'];
        $row['overrideReasons'] = array_values(array_map(
            static fn (mixed $reason): array => [
                'type' => is_array($reason) && is_string($reason['type'] ?? null) ? $reason['type'] : '',
                'comment' => is_array($reason) && is_string($reason['comment'] ?? null) ? $reason['comment'] : null,
            ],
            is_array($row['overrideReasons']) ? $row['overrideReasons'] : [],
        ));
        // A record with no DKIM or SPF result keeps an empty string.
        foreach (['dkimDomain', 'dkimSelector', 'dkimResult', 'spfDomain'] as $column) {
            if ('' === $row[$column]) {
                $row[$column] = null;
            }
        }

        return $row;
    }

    private static function csvCell(mixed $value): string
    {
        return Export::csvCell($value);
    }
}
