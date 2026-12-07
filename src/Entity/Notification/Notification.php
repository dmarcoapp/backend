<?php

declare(strict_types=1);

namespace App\Entity\Notification;

use App\Entity\FilterableInterface;
use App\Entity\SortableInterface;
use App\Enum\Notification\NotificationEvent;
use App\Enum\Notification\NotificationSeverity;
use App\Repository\Notification\NotificationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Something DMARCo told the operator about. Every notification is kept here,
 * for the dashboard, whether or not a channel sent it on.
 */
#[ORM\Entity(repositoryClass: NotificationRepository::class)]
#[ORM\Table(name: 'notification')]
#[ORM\Index(name: 'idx_notification_created_at', fields: ['createdAt'])]
#[ORM\Index(name: 'idx_notification_seen_at', fields: ['seenAt'])]
class Notification implements FilterableInterface, SortableInterface
{
    public const string DELIVERY_PENDING = 'pending';
    public const string DELIVERY_SENT = 'sent';
    public const string DELIVERY_FAILED = 'failed';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 32, enumType: NotificationEvent::class)]
    private NotificationEvent $event;

    #[ORM\Column(length: 16, enumType: NotificationSeverity::class)]
    private NotificationSeverity $severity;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $body;

    /**
     * @var list<array{label: string, value: string}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $facts = [];

    /**
     * Where on the dashboard the notification leads, such as /domains/example.com.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $linkPath = null;

    /**
     * A longer plain-text version, such as the whole weekly overview.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $details = null;

    /**
     * What became of sending it to each channel, by channel id.
     *
     * @var array<string, array{channel: string, type: string, status: string, at: string, error: ?string}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $deliveries = [];

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $seenAt = null;

    /**
     * When the operator confirmed an account security notification. Until
     * then the dashboard keeps it in front of them.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $acknowledgedAt = null;

    /**
     * The sign-in that raised it, when one did. Only an older sign-in can
     * confirm it, see SignInSession.
     */
    #[ORM\Column(type: Types::STRING, length: 36, nullable: true)]
    private ?string $raisedBySession = null;

    // A sample sent from the settings page. It is never stored.
    private bool $test = false;

    /**
     * @param list<array{label: string, value: string}> $facts
     */
    public function __construct(
        NotificationEvent $event,
        NotificationSeverity $severity,
        string $title,
        string $body,
        array $facts = [],
        ?string $linkPath = null,
        ?string $details = null,
    ) {
        $this->id = Uuid::v7();
        $this->event = $event;
        $this->severity = $severity;
        $this->title = mb_substr($title, 0, 255);
        $this->body = $body;
        $this->facts = $facts;
        $this->linkPath = $linkPath;
        $this->details = $details;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    #[\Override]
    public static function getAvailableFilterFields(): array
    {
        return ['event', 'severity', 'createdAt'];
    }

    #[\Override]
    public static function getAvailableSortFields(): array
    {
        return ['createdAt'];
    }

    #[\Override]
    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): NotificationEvent
    {
        return $this->event;
    }

    public function getSeverity(): NotificationSeverity
    {
        return $this->severity;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    public function getFacts(): array
    {
        return $this->facts;
    }

    public function getLinkPath(): ?string
    {
        return $this->linkPath;
    }

    public function getDetails(): ?string
    {
        return $this->details;
    }

    /**
     * @return array<string, array{channel: string, type: string, status: string, at: string, error: ?string}>
     */
    public function getDeliveries(): array
    {
        return $this->deliveries;
    }

    public function recordDelivery(NotificationChannel $channel, string $status, ?string $error = null): static
    {
        $this->deliveries[$channel->getId()->toRfc4122()] = [
            'at' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
            'channel' => $channel->getName(),
            'error' => $error,
            'status' => $status,
            'type' => $channel->getType()->value,
        ];

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getSeenAt(): ?\DateTimeImmutable
    {
        return $this->seenAt;
    }

    public function isSeen(): bool
    {
        return null !== $this->seenAt;
    }

    public function markSeen(\DateTimeImmutable $at): static
    {
        $this->seenAt ??= $at;

        return $this;
    }

    public function getRaisedBySession(): ?string
    {
        return $this->raisedBySession;
    }

    public function setRaisedBySession(?string $raisedBySession): static
    {
        $this->raisedBySession = $raisedBySession;

        return $this;
    }

    public function markTest(): static
    {
        $this->test = true;

        return $this;
    }

    public function isTest(): bool
    {
        return $this->test;
    }

    public function needsAcknowledgment(): bool
    {
        return $this->event->isAccountSecurity() && null === $this->acknowledgedAt;
    }

    public function getAcknowledgedAt(): ?\DateTimeImmutable
    {
        return $this->acknowledgedAt;
    }

    public function acknowledge(\DateTimeImmutable $at): static
    {
        $this->acknowledgedAt ??= $at;
        $this->markSeen($at);

        return $this;
    }
}
