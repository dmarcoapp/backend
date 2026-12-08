<?php

declare(strict_types=1);

namespace App\Service\DMARC;

use App\Entity\DMARC\FailureReport;
use App\Entity\Intake\Mailbox;
use App\Enum\Email\ReportSource;
use App\Repository\DMARC\FailureReportRepository;
use App\Service\Intake\IngestOutcome;
use App\Service\Intake\ReportIngestor;
use App\Service\User\BlocklistMatcher;
use Psr\Log\LoggerInterface;

/**
 * Stores a failure report whole, as it arrived. The sender blocklist and the
 * domain blocklist apply as they do to aggregate reports.
 */
final readonly class FailureReportIngestor
{
    private const int MAX_FIELD_LENGTH = 255;

    public function __construct(
        private FailureReportRepository $repository,
        private BlocklistMatcher $blocklistMatcher,
        private LoggerInterface $logger,
    ) {}

    public function ingest(FailureReportData $data, ReportSource $source, ?Mailbox $mailbox = null): IngestOutcome
    {
        $raw = FailureReportReader::text((string) $data->message);
        // A report without a Message-ID is told apart by its content.
        $messageId = self::field($data->message->messageId() ?? sprintf('<%s@failure.dmarco>', hash('sha256', $raw)));
        $fromAddress = self::field(ReportIngestor::normalizeAddress($data->message->from()?->email() ?? 'unknown'));

        if (null !== $this->repository->findOneBy(['messageId' => $messageId])) {
            $this->logger->info('Failure report already received.', ['messageId' => $messageId]);

            return IngestOutcome::ALREADY_RECEIVED;
        }

        if ($this->blocklistMatcher->isBlocked($fromAddress)
            || (null !== $data->reportedDomain && $this->blocklistMatcher->isDomainBlocked($data->reportedDomain))) {
            $this->logger->info('Failure report blocked by the blocklist.', ['messageId' => $messageId]);

            return IngestOutcome::BLOCKED;
        }

        $report = new FailureReport(
            receivedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            source: $source,
            messageId: $messageId,
            fromAddress: $fromAddress,
            rawMessage: $raw,
        );
        $report
            ->setMailbox($mailbox)
            ->setReportedDomain($data->reportedDomain)
            ->setSourceIp($data->sourceIp)
            ->setAuthFailure($data->authFailure)
            ->setDeliveryResult($data->deliveryResult)
            ->setArrivalDate($data->arrivalDate)
            ->setOriginalMailFrom($data->originalMailFrom)
            ->setOriginalRcptTo($data->originalRcptTo)
            ->setOriginalFrom($data->originalFrom)
            ->setOriginalSubject($data->originalSubject)
            ->setUserAgent($data->userAgent)
            ->setFields($data->fields)
            ->setOriginalHeaders($data->originalHeaders)
        ;

        $this->repository->save($report);

        return IngestOutcome::ACCEPTED;
    }

    private static function field(string $value): string
    {
        return mb_substr(trim($value), 0, self::MAX_FIELD_LENGTH);
    }
}
