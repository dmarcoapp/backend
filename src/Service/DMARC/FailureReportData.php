<?php

declare(strict_types=1);

namespace App\Service\DMARC;

use DirectoryTree\ImapEngine\MessageInterface;

/**
 * A failure report as read from the message that carried it, before it is
 * stored.
 */
final readonly class FailureReportData
{
    /**
     * @param array<string, list<string>> $fields
     */
    public function __construct(
        public MessageInterface $message,
        public array $fields,
        public ?string $reportedDomain,
        public ?string $sourceIp,
        public ?string $authFailure,
        public ?string $deliveryResult,
        public ?\DateTimeImmutable $arrivalDate,
        public ?string $originalMailFrom,
        public ?string $originalRcptTo,
        public ?string $originalFrom,
        public ?string $originalSubject,
        public ?string $userAgent,
        public ?string $originalHeaders,
    ) {}
}
