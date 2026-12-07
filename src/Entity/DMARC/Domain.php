<?php

declare(strict_types=1);

namespace App\Entity\DMARC;

use App\Entity\EntityInterface;
use App\Entity\FilterableInterface;
use App\Entity\SortableInterface;
use App\Enum\DMARC\Domain\ProtectionLevel;
use App\Repository\DMARC\DomainRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: DomainRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_DOMAIN', fields: ['domain'])]
class Domain implements EntityInterface, FilterableInterface, SortableInterface
{
    public const int CHECK_COOLDOWN_SECONDS = 60;

    // A domain missing from DNS this many checks in a row, over at least
    // INACTIVE_AFTER_DAYS - 1 days, counts as gone: the daily check has then
    // missed it on three different days.
    public const int INACTIVE_AFTER_CHECKS = 3;
    public const int INACTIVE_AFTER_DAYS = 3;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\Column(length: 255)]
    private string $domain;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastChecked = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $dmarcRecord = null;

    #[ORM\Column(nullable: true, enumType: ProtectionLevel::class)]
    private ?ProtectionLevel $protectionLevel = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(nullable: true)]
    private ?bool $isConfiguredCorrectly = null;

    /**
     * When the newest report for this domain reached DMARCo.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastReportAt = null;

    /**
     * The first check of the current run of checks that found the domain
     * missing from DNS. Null while the last check found it.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $missingSince = null;

    /**
     * How many checks in a row found the domain missing from DNS.
     */
    #[ORM\Column(options: ['default' => 0])]
    private int $missingCheckCount = 0;

    /**
     * When the domain was found missing from DNS for the third day in a row.
     * Null while the domain is active.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $inactiveSince = null;

    // TODO: $dmarcRecordTTL

    public function __construct(string $domain)
    {
        $this->domain = $domain;
        $this->createdAt = new \DateTimeImmutable();
    }

    #[\Override]
    public static function getAvailableFilterFields(): array
    {
        return ['domain'];
    }

    #[\Override]
    public static function getAvailableSortFields(): array
    {
        return ['domain', 'lastChecked', 'lastReportAt', 'protectionLevel', 'createdAt'];
    }

    #[\Override]
    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getDomain(): string
    {
        return $this->domain;
    }

    /**
     * How long until the domain may be checked on demand again: a check
     * waits CHECK_COOLDOWN_SECONDS after the last one, whether that came from
     * the schedule or from a request. Zero when it may be checked now.
     */
    public function secondsUntilNextCheck(): int
    {
        if (null === $this->lastChecked) {
            return 0;
        }

        return max(0, $this->lastChecked->getTimestamp() + self::CHECK_COOLDOWN_SECONDS - time());
    }

    public function getLastChecked(): ?\DateTimeImmutable
    {
        return $this->lastChecked;
    }

    public function setLastChecked(?\DateTimeImmutable $lastChecked): static
    {
        $this->lastChecked = $lastChecked;

        return $this;
    }

    public function getDmarcRecord(): ?string
    {
        return $this->dmarcRecord;
    }

    public function setDmarcRecord(?string $dmarcRecord): static
    {
        $this->dmarcRecord = $dmarcRecord;

        return $this;
    }

    public function getProtectionLevel(): ?ProtectionLevel
    {
        return $this->protectionLevel;
    }

    public function setProtectionLevel(?ProtectionLevel $protectionLevel): static
    {
        $this->protectionLevel = $protectionLevel;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function isConfiguredCorrectly(): ?bool
    {
        return $this->isConfiguredCorrectly;
    }

    public function setIsConfiguredCorrectly(?bool $isConfiguredCorrectly): static
    {
        $this->isConfiguredCorrectly = $isConfiguredCorrectly;

        return $this;
    }

    public function getLastReportAt(): ?\DateTimeImmutable
    {
        return $this->lastReportAt;
    }

    public function setLastReportAt(?\DateTimeImmutable $lastReportAt): static
    {
        $this->lastReportAt = $lastReportAt;

        return $this;
    }

    /**
     * Moves the last report time forward only, so a report that reaches
     * DMARCo late, or is processed again, never turns it back.
     */
    public function recordReportReceived(\DateTimeImmutable $receivedAt): static
    {
        if (null === $this->lastReportAt || $receivedAt > $this->lastReportAt) {
            $this->lastReportAt = $receivedAt;
        }

        return $this;
    }

    public function getMissingSince(): ?\DateTimeImmutable
    {
        return $this->missingSince;
    }

    public function getMissingCheckCount(): int
    {
        return $this->missingCheckCount;
    }

    public function getInactiveSince(): ?\DateTimeImmutable
    {
        return $this->inactiveSince;
    }

    public function isInactive(): bool
    {
        return null !== $this->inactiveSince;
    }

    /**
     * A check found the domain in DNS, so any run of misses is over.
     */
    public function recordFoundInDns(): static
    {
        $this->missingSince = null;
        $this->missingCheckCount = 0;
        $this->inactiveSince = null;

        return $this;
    }

    /**
     * A check found no trace of the domain in DNS. The third miss in a row
     * marks it inactive, provided the misses span three days, so checks run
     * by hand on the same day cannot do it sooner.
     */
    public function recordMissingFromDns(\DateTimeImmutable $checkedAt): static
    {
        $this->missingSince ??= $checkedAt;
        ++$this->missingCheckCount;

        if (null !== $this->inactiveSince || $this->missingCheckCount < self::INACTIVE_AFTER_CHECKS) {
            return $this;
        }

        $span = $checkedAt->getTimestamp() - $this->missingSince->getTimestamp();
        if ($span >= (self::INACTIVE_AFTER_DAYS - 1) * 86400) {
            $this->inactiveSince = $checkedAt;
        }

        return $this;
    }
}
