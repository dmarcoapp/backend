<?php

declare(strict_types=1);

namespace App\DTO\Output\DMARC;

use App\Enum\DMARC\AlignmentType;
use App\Enum\DMARC\DispositionType;
use App\Enum\Email\ReportSource;
use Symfony\Component\Uid\Uuid;

final class ReportApi
{
    public Uuid $id;
    public ?\DateTimeInterface $receivedAt;
    public ?ReportSource $source;
    public ?string $fromAddress;
    public ?string $reportingOrganization;
    public ?string $reportingOrganizationEmail;
    public ?string $reportingOrganizationExtraContact;
    public ?string $reportId;
    public ?bool $isVerified;

    /** Read from XML that is not well-formed: records may be missing. */
    public bool $recovered = false;
    public ?\DateTimeInterface $beginDate;
    public ?\DateTimeInterface $endDate;
    public ?string $domain;
    public ?string $domainId;
    public ?AlignmentType $adkimPolicy;
    public ?AlignmentType $aspfPolicy;
    public ?DispositionType $pPolicy;
    public ?DispositionType $spPolicy;
    public ?int $pctPolicy;
    public ?DispositionType $npPolicy;

    /** RFC 9990: "y" when the published policy was in test mode (t=y). */
    public ?string $testingPolicy = null;

    /** RFC 9990: how the receiver found the policy, "psl" or "treewalk". */
    public ?string $discoveryMethod = null;
    public ?string $foPolicy = null;

    /** RFC 9990: the software that wrote the report. */
    public ?string $generator = null;

    /**
     * What the reporter says went wrong while it made the report.
     *
     * @var list<string>
     */
    public array $reportErrors = [];
    public ?int $sumCount;
    public ?float $dmarcCompliance;
    public ?float $spfCompliance;
    public ?float $dkimCompliance;

    public function __construct(Uuid $id)
    {
        $this->id = $id;
    }
}
