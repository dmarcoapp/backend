<?php

declare(strict_types=1);

namespace App\Entity\DMARC;

use App\Entity\FilterableInterface;
use App\Entity\Intake\Mailbox;
use App\Entity\SortableInterface;
use App\Enum\Email\ReportSource;
use App\Repository\DMARC\FailureReportRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * A DMARC failure report (RFC 6591): one message that failed authentication,
 * as a receiver described it. It is kept whole, the message it describes
 * included, which may carry personal data; it goes with the aggregate
 * reports when their retention runs out.
 */
#[ORM\Entity(repositoryClass: FailureReportRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_failure_report_message_id', fields: ['messageId'])]
#[ORM\Index(name: 'idx_failure_report_received_at', fields: ['receivedAt'])]
#[ORM\Index(name: 'idx_failure_report_domain', fields: ['reportedDomain'])]
class FailureReport implements FilterableInterface, SortableInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    /** When DMARCo stored it. Retention counts from here. */
    #[ORM\Column]
    private \DateTimeImmutable $receivedAt;

    #[ORM\Column(length: 16, enumType: ReportSource::class)]
    private ReportSource $source;

    /** The report email's own Message-ID, which tells copies apart. */
    #[ORM\Column(length: 255)]
    private string $messageId;

    /** Who sent the report. */
    #[ORM\Column(length: 255)]
    private string $fromAddress;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Mailbox $mailbox = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $reportedDomain = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $sourceIp = null;

    /** dkim, spf, dmarc, bodyhash, revoked or signature, as the report says. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $authFailure = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $deliveryResult = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $arrivalDate = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $originalMailFrom = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $originalRcptTo = null;

    /** The From header of the message that failed. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $originalFrom = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $originalSubject = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $userAgent = null;

    /**
     * Every field of the machine-readable part, each with all its values.
     *
     * @var array<string, list<string>>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $fields = [];

    /** The headers of the message that failed, when the report includes them. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $originalHeaders = null;

    /** The report email as it arrived. */
    #[ORM\Column(type: Types::TEXT)]
    private string $rawMessage;

    public function __construct(
        \DateTimeImmutable $receivedAt,
        ReportSource $source,
        string $messageId,
        string $fromAddress,
        string $rawMessage,
    ) {
        $this->receivedAt = $receivedAt;
        $this->source = $source;
        $this->messageId = $messageId;
        $this->fromAddress = $fromAddress;
        $this->rawMessage = $rawMessage;
    }

    #[\Override]
    public static function getAvailableFilterFields(): array
    {
        return [
            'arrivalDate',
            'authFailure',
            'deliveryResult',
            'fromAddress',
            'originalFrom',
            'originalMailFrom',
            'receivedAt',
            'reportedDomain',
            'source',
            'sourceIp',
        ];
    }

    #[\Override]
    public static function getAvailableSortFields(): array
    {
        return [
            'arrivalDate',
            'authFailure',
            'receivedAt',
            'reportedDomain',
            'sourceIp',
        ];
    }

    #[\Override]
    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getReceivedAt(): \DateTimeImmutable
    {
        return $this->receivedAt;
    }

    public function getSource(): ReportSource
    {
        return $this->source;
    }

    public function getMessageId(): string
    {
        return $this->messageId;
    }

    public function getFromAddress(): string
    {
        return $this->fromAddress;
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

    public function getReportedDomain(): ?string
    {
        return $this->reportedDomain;
    }

    public function setReportedDomain(?string $reportedDomain): static
    {
        $this->reportedDomain = $reportedDomain;

        return $this;
    }

    public function getSourceIp(): ?string
    {
        return $this->sourceIp;
    }

    public function setSourceIp(?string $sourceIp): static
    {
        $this->sourceIp = $sourceIp;

        return $this;
    }

    public function getAuthFailure(): ?string
    {
        return $this->authFailure;
    }

    public function setAuthFailure(?string $authFailure): static
    {
        $this->authFailure = $authFailure;

        return $this;
    }

    public function getDeliveryResult(): ?string
    {
        return $this->deliveryResult;
    }

    public function setDeliveryResult(?string $deliveryResult): static
    {
        $this->deliveryResult = $deliveryResult;

        return $this;
    }

    public function getArrivalDate(): ?\DateTimeImmutable
    {
        return $this->arrivalDate;
    }

    public function setArrivalDate(?\DateTimeImmutable $arrivalDate): static
    {
        $this->arrivalDate = $arrivalDate;

        return $this;
    }

    public function getOriginalMailFrom(): ?string
    {
        return $this->originalMailFrom;
    }

    public function setOriginalMailFrom(?string $originalMailFrom): static
    {
        $this->originalMailFrom = $originalMailFrom;

        return $this;
    }

    public function getOriginalRcptTo(): ?string
    {
        return $this->originalRcptTo;
    }

    public function setOriginalRcptTo(?string $originalRcptTo): static
    {
        $this->originalRcptTo = $originalRcptTo;

        return $this;
    }

    public function getOriginalFrom(): ?string
    {
        return $this->originalFrom;
    }

    public function setOriginalFrom(?string $originalFrom): static
    {
        $this->originalFrom = $originalFrom;

        return $this;
    }

    public function getOriginalSubject(): ?string
    {
        return $this->originalSubject;
    }

    public function setOriginalSubject(?string $originalSubject): static
    {
        $this->originalSubject = $originalSubject;

        return $this;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function setUserAgent(?string $userAgent): static
    {
        $this->userAgent = $userAgent;

        return $this;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * @param array<string, list<string>> $fields
     */
    public function setFields(array $fields): static
    {
        $this->fields = $fields;

        return $this;
    }

    public function getOriginalHeaders(): ?string
    {
        return $this->originalHeaders;
    }

    public function setOriginalHeaders(?string $originalHeaders): static
    {
        $this->originalHeaders = $originalHeaders;

        return $this;
    }

    public function getRawMessage(): string
    {
        return $this->rawMessage;
    }
}
