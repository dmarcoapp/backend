<?php

declare(strict_types=1);

namespace App\Service\Intake;

use App\Entity\Intake\ApiIntakeKey;
use App\Entity\Intake\Mailbox;
use App\Enum\Email\ReportSource;

/**
 * A report that arrived, unpacked, whichever way it came in: the XML of a
 * DMARC aggregate report or the JSON of a TLS report.
 */
final readonly class IncomingReport
{
    public function __construct(
        public ReportSource $source,
        public string $messageId,
        public string $fromAddress,
        public string $toAddress,
        public string $filename,
        public string $content,
        public ?Mailbox $mailbox = null,
        public ?int $imapUid = null,
        public ?ApiIntakeKey $apiKey = null,
    ) {}
}
