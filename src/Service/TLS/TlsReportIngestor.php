<?php

declare(strict_types=1);

namespace App\Service\TLS;

use App\Entity\TLS\TlsReport;
use App\Entity\TLS\TlsReportPolicy;
use App\Repository\TLS\TlsReportRepository;
use App\Service\Intake\IncomingReport;
use App\Service\Intake\IngestOutcome;
use App\Service\Intake\ReportIngestor;
use App\Service\User\BlocklistMatcher;
use Psr\Log\LoggerInterface;

/**
 * Stores a TLS report that arrived from a mailbox or the API. It is small and
 * needs no lookups, so it is stored right away, not queued. The sender
 * blocklist applies as it does to DMARC reports, and a policy for a domain on
 * the domain blocklist is left out.
 */
final readonly class TlsReportIngestor
{
    private const int MAX_FIELD_LENGTH = 255;

    public function __construct(
        private TlsReportRepository $repository,
        private BlocklistMatcher $blocklistMatcher,
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws TlsReportException when the report cannot be read
     */
    public function ingest(IncomingReport $incoming): IngestOutcome
    {
        $parsed = TlsReportParser::parse($incoming->content);
        $fromAddress = self::field(ReportIngestor::normalizeAddress($incoming->fromAddress));

        if (null !== $this->repository->findOneByOrigin($parsed->organizationName, $parsed->reportId)) {
            $this->logger->info('TLS report already received.', ['reportId' => $parsed->reportId]);

            return IngestOutcome::ALREADY_RECEIVED;
        }

        if ($this->blocklistMatcher->isBlocked($fromAddress)) {
            $this->logger->info('TLS report blocked by the blocklist.', ['fromAddress' => $fromAddress]);

            return IngestOutcome::BLOCKED;
        }

        $policies = array_values(array_filter(
            $parsed->policies,
            fn (ParsedTlsPolicy $policy): bool => !$this->blocklistMatcher->isDomainBlocked($policy->domain),
        ));
        if ([] === $policies) {
            $this->logger->info('TLS report dropped: all its domains are on the blocklist.', ['reportId' => $parsed->reportId]);

            return IngestOutcome::BLOCKED;
        }

        $report = new TlsReport(
            organizationName: $parsed->organizationName,
            reportId: $parsed->reportId,
            beginDate: $parsed->begin,
            endDate: $parsed->end,
            rawJson: $incoming->content,
            receivedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            source: $incoming->source,
            fromAddress: $fromAddress,
            messageId: self::field($incoming->messageId),
        );
        $report
            ->setContactInfo($parsed->contactInfo)
            ->setMailbox($incoming->mailbox)
            ->setApiKey($incoming->apiKey)
        ;

        foreach ($policies as $policy) {
            $report->addPolicy(new TlsReportPolicy(
                report: $report,
                policyType: $policy->type,
                policyDomain: $policy->domain,
                policyStrings: $policy->strings,
                mxHosts: $policy->mxHosts,
                successfulSessions: $policy->successfulSessions,
                failedSessions: $policy->failedSessions,
                failureDetails: $policy->failureDetails,
            ));
        }

        $this->repository->save($report);

        return IngestOutcome::ACCEPTED;
    }

    private static function field(string $value): string
    {
        return mb_substr(trim($value), 0, self::MAX_FIELD_LENGTH);
    }
}
