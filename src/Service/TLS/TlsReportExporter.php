<?php

declare(strict_types=1);

namespace App\Service\TLS;

use App\DTO\Input\Common\Pagination;
use App\Entity\TLS\TlsReportPolicy;
use App\Enum\Common\FiltrationOperator;
use App\Helper\Export;
use App\Repository\TLS\TlsReportRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * Writes the SMTP TLS reports a listing's filters select, one row per policy
 * with its report's details, as CSV or JSON. When the filters name a policy
 * domain, only the policies of that domain are written.
 */
final readonly class TlsReportExporter
{
    /** The columns of a CSV export, and the keys of a JSON one. */
    public const array COLUMNS = [
        'organizationName',
        'reportId',
        'beginDate',
        'endDate',
        'policyDomain',
        'policyType',
        'mxHosts',
        'successfulSessions',
        'failedSessions',
        'failureDetails',
    ];
    private const string DOMAIN_FILTER_FIELD = 'policies.policyDomain';

    public function __construct(
        private TlsReportRepository $repository,
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * @param resource $stream
     */
    public function writeCsv(Pagination $pagination, $stream): void
    {
        Export::writeCsv($stream, self::COLUMNS, $this->rows($pagination), static function (array $row): array {
            $row['mxHosts'] = implode(' ', $row['mxHosts']);
            // The failures by result, such as "certificate-expired: 12".
            $row['failureDetails'] = implode('; ', array_map(
                static fn (array $detail): string => sprintf('%s: %d', (string) ($detail['resultType'] ?? 'unknown'), (int) ($detail['failedSessionCount'] ?? 0)),
                $row['failureDetails'],
            ));

            return $row;
        });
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
        $domainFilters = self::domainFilters($pagination);
        foreach ($this->repository->iterateFilteredReportIds($pagination) as $reportIds) {
            $queryBuilder = $this->entityManager->createQueryBuilder()
                ->select('p', 't')
                ->from(TlsReportPolicy::class, 'p')
                ->join('p.report', 't')
                ->orderBy('t.beginDate', 'ASC')
                ->addOrderBy('t.id', 'ASC')
                ->addOrderBy('p.policyDomain', 'ASC')
            ;
            $placeholders = [];
            foreach ($reportIds as $i => $reportId) {
                $placeholders[] = ':report'.$i;
                $queryBuilder->setParameter('report'.$i, $reportId, UuidType::NAME);
            }
            $queryBuilder->where(sprintf('t.id IN (%s)', implode(', ', $placeholders)));

            /** @var list<TlsReportPolicy> $policies */
            $policies = $queryBuilder->getQuery()->getResult();
            foreach ($policies as $policy) {
                if (self::matches($policy->getPolicyDomain(), $domainFilters)) {
                    yield self::row($policy);
                }
            }
            // The policies are only read, so they need not stay in memory.
            foreach ($policies as $policy) {
                $this->entityManager->detach($policy);
                $this->entityManager->detach($policy->getReport());
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(TlsReportPolicy $policy): array
    {
        $report = $policy->getReport();

        return [
            'organizationName' => $report->getOrganizationName(),
            'reportId' => $report->getReportId(),
            'beginDate' => Export::value($report->getBeginDate()),
            'endDate' => Export::value($report->getEndDate()),
            'policyDomain' => $policy->getPolicyDomain(),
            'policyType' => $policy->getPolicyType(),
            'mxHosts' => $policy->getMxHosts(),
            'successfulSessions' => $policy->getSuccessfulSessions(),
            'failedSessions' => $policy->getFailedSessions(),
            'failureDetails' => $policy->getFailureDetails(),
        ];
    }

    /**
     * The filters on the policy domain, by operator.
     *
     * @return list<array{FiltrationOperator, string}>
     */
    private static function domainFilters(Pagination $pagination): array
    {
        $filters = [];
        foreach ($pagination->filter as $key => $value) {
            [$operator, $field] = array_pad(explode(':', (string) $key, 2), 2, '');
            $operator = FiltrationOperator::tryFrom($operator);
            if (self::DOMAIN_FILTER_FIELD === $field && null !== $operator) {
                $filters[] = [$operator, mb_strtolower((string) $value)];
            }
        }

        return $filters;
    }

    /**
     * Whether the domain passes the filters, compared as the listing does.
     *
     * @param list<array{FiltrationOperator, string}> $filters
     */
    private static function matches(string $domain, array $filters): bool
    {
        $domain = mb_strtolower($domain);
        foreach ($filters as [$operator, $value]) {
            $matches = match ($operator) {
                FiltrationOperator::EQUALS => $domain === $value,
                FiltrationOperator::NOT_EQUALS => $domain !== $value,
                FiltrationOperator::CONTAINS => str_contains($domain, $value),
                FiltrationOperator::NOT_CONTAINS => !str_contains($domain, $value),
                FiltrationOperator::IN => in_array($domain, explode(',', $value), true),
                FiltrationOperator::NOT_IN => !in_array($domain, explode(',', $value), true),
                default => true,
            };
            if (!$matches) {
                return false;
            }
        }

        return true;
    }
}
