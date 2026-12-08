<?php

declare(strict_types=1);

namespace App\Entity\TLS;

use App\Entity\FilterableInterface;
use App\Entity\Intake\ApiIntakeKey;
use App\Entity\Intake\Mailbox;
use App\Entity\SortableInterface;
use App\Enum\Email\ReportSource;
use App\Repository\TLS\TlsReportRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * An SMTP TLS report (RFC 8460): how many sessions a sending organization
 * delivered over TLS to the domain's mail servers, and why the others failed.
 */
#[ORM\Entity(repositoryClass: TlsReportRepository::class)]
// RFC 8460 makes the report ID unique to the organization that sends it, so
// the same pair is the same report delivered twice.
#[ORM\UniqueConstraint(name: 'uniq_tls_report_origin', fields: ['organizationName', 'reportId'])]
#[ORM\Index(name: 'idx_tls_report_received_at', fields: ['receivedAt'])]
class TlsReport implements FilterableInterface, SortableInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\Column(length: 255)]
    private string $organizationName;

    #[ORM\Column(length: 255)]
    private string $reportId;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $contactInfo = null;

    #[ORM\Column]
    private \DateTimeImmutable $beginDate;

    #[ORM\Column]
    private \DateTimeImmutable $endDate;

    /** The sum over the report's policies. */
    #[ORM\Column(type: Types::BIGINT)]
    private int|string $successfulSessions = 0;

    /** The sum over the report's policies. */
    #[ORM\Column(type: Types::BIGINT)]
    private int|string $failedSessions = 0;

    /** The report as it arrived, unpacked. */
    #[ORM\Column(type: Types::TEXT)]
    private string $rawJson;

    /** When DMARCo stored it. Retention counts from here. */
    #[ORM\Column]
    private \DateTimeImmutable $receivedAt;

    #[ORM\Column(length: 16, enumType: ReportSource::class)]
    private ReportSource $source;

    #[ORM\Column(length: 255)]
    private string $fromAddress;

    #[ORM\Column(length: 255)]
    private string $messageId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Mailbox $mailbox = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ApiIntakeKey $apiKey = null;

    /**
     * @var Collection<int, TlsReportPolicy>
     */
    #[ORM\OneToMany(targetEntity: TlsReportPolicy::class, mappedBy: 'report', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['policyDomain' => 'ASC'])]
    private Collection $policies;

    public function __construct(
        string $organizationName,
        string $reportId,
        \DateTimeImmutable $beginDate,
        \DateTimeImmutable $endDate,
        string $rawJson,
        \DateTimeImmutable $receivedAt,
        ReportSource $source,
        string $fromAddress,
        string $messageId,
    ) {
        $this->organizationName = $organizationName;
        $this->reportId = $reportId;
        $this->beginDate = $beginDate;
        $this->endDate = $endDate;
        $this->rawJson = $rawJson;
        $this->receivedAt = $receivedAt;
        $this->source = $source;
        $this->fromAddress = $fromAddress;
        $this->messageId = $messageId;
        $this->policies = new ArrayCollection();
    }

    #[\Override]
    public static function getAvailableFilterFields(): array
    {
        return [
            'beginDate',
            'endDate',
            'failedSessions',
            'organizationName',
            'policies.policyDomain',
            'receivedAt',
            'source',
            'successfulSessions',
        ];
    }

    #[\Override]
    public static function getAvailableSortFields(): array
    {
        return [
            'beginDate',
            'endDate',
            'failedSessions',
            'organizationName',
            'receivedAt',
            'successfulSessions',
        ];
    }

    #[\Override]
    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getOrganizationName(): string
    {
        return $this->organizationName;
    }

    public function getReportId(): string
    {
        return $this->reportId;
    }

    public function getContactInfo(): ?string
    {
        return $this->contactInfo;
    }

    public function setContactInfo(?string $contactInfo): static
    {
        $this->contactInfo = $contactInfo;

        return $this;
    }

    public function getBeginDate(): \DateTimeImmutable
    {
        return $this->beginDate;
    }

    public function getEndDate(): \DateTimeImmutable
    {
        return $this->endDate;
    }

    public function getSuccessfulSessions(): int
    {
        return (int) $this->successfulSessions;
    }

    public function getFailedSessions(): int
    {
        return (int) $this->failedSessions;
    }

    public function getRawJson(): string
    {
        return $this->rawJson;
    }

    public function getReceivedAt(): \DateTimeImmutable
    {
        return $this->receivedAt;
    }

    public function getSource(): ReportSource
    {
        return $this->source;
    }

    public function getFromAddress(): string
    {
        return $this->fromAddress;
    }

    public function getMessageId(): string
    {
        return $this->messageId;
    }

    public function getMailbox(): ?Mailbox
    {
        return $this->mailbox;
    }

    public function setMailbox(?Mailbox $mailbox): static
    {
        $this->mailbox = $mailbox;

        return $this;
    }

    public function getApiKey(): ?ApiIntakeKey
    {
        return $this->apiKey;
    }

    public function setApiKey(?ApiIntakeKey $apiKey): static
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    /**
     * @return Collection<int, TlsReportPolicy>
     */
    public function getPolicies(): Collection
    {
        return $this->policies;
    }

    public function addPolicy(TlsReportPolicy $policy): static
    {
        if (!$this->policies->contains($policy)) {
            $this->policies->add($policy);
            $this->successfulSessions = $this->getSuccessfulSessions() + $policy->getSuccessfulSessions();
            $this->failedSessions = $this->getFailedSessions() + $policy->getFailedSessions();
        }

        return $this;
    }
}
