<?php

declare(strict_types=1);

namespace App\DTO\Output\DMARC;

use App\Enum\Email\ReportSource;
use Symfony\Component\Uid\Uuid;

final class FailureReportApi
{
    public Uuid $id;
    public \DateTimeInterface $receivedAt;
    public ReportSource $source;
    public string $fromAddress;
    public ?string $reportedDomain;
    public ?string $domainId;
    public ?string $sourceIp;
    public ?string $authFailure;
    public ?string $deliveryResult;
    public ?\DateTimeInterface $arrivalDate;
    public ?string $originalMailFrom;
    public ?string $originalRcptTo;
    public ?string $originalFrom;
    public ?string $originalSubject;
    public ?string $userAgent;

    /**
     * Only in the single report, not in the list.
     *
     * @var null|array<string, list<string>>
     */
    public ?array $fields = null;

    /** Only in the single report, not in the list. */
    public ?string $originalHeaders = null;

    public function __construct(Uuid $id)
    {
        $this->id = $id;
    }
}
