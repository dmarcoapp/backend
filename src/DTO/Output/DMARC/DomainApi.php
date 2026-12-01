<?php

declare(strict_types=1);

namespace App\DTO\Output\DMARC;

use App\Enum\DMARC\Domain\ProtectionLevel;
use Symfony\Component\Uid\Uuid;

final class DomainApi
{
    public Uuid $id;
    public ?string $domain;
    public ?\DateTimeInterface $lastChecked;
    public ?\DateTimeInterface $lastReportAt;
    public ?string $dmarcRecord;
    public ?bool $isConfiguredCorrectly;
    public ?ProtectionLevel $protectionLevel;
    public ?\DateTimeInterface $createdAt;

    /**
     * The first of the checks in a row that found no trace of the domain in
     * DNS; null while the last check found it.
     */
    public ?\DateTimeInterface $missingSince;

    /**
     * When the domain was marked inactive, after three days missing from DNS;
     * null while it is active.
     */
    public ?\DateTimeInterface $inactiveSince;

    public function __construct(Uuid $id)
    {
        $this->id = $id;
    }
}
