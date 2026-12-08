<?php

declare(strict_types=1);

namespace App\DTO\Output\TLS;

use App\Enum\Email\ReportSource;
use Symfony\Component\Uid\Uuid;

final class TlsReportApi
{
    public Uuid $id;
    public string $organizationName;
    public string $reportId;
    public ?string $contactInfo;
    public \DateTimeInterface $beginDate;
    public \DateTimeInterface $endDate;
    public int $successfulSessions;
    public int $failedSessions;
    public \DateTimeInterface $receivedAt;
    public ReportSource $source;
    public string $fromAddress;

    /** @var list<string> */
    public array $policyDomains = [];

    /**
     * Only in the single report, not in the list.
     *
     * @var null|list<TlsReportPolicyApi>
     */
    public ?array $policies = null;

    public function __construct(Uuid $id)
    {
        $this->id = $id;
    }
}
