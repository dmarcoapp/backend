<?php

declare(strict_types=1);

namespace App\Entity\Notification;

use App\Enum\Notification\NotificationChannelType;
use App\Enum\Notification\NotificationEvent;
use App\Repository\Notification\NotificationChannelRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * A place notifications are sent to, such as an ntfy topic or a Discord
 * webhook, and the kinds of notification it takes.
 */
#[ORM\Entity(repositoryClass: NotificationChannelRepository::class)]
#[ORM\Table(name: 'notification_channel')]
class NotificationChannel
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 16, enumType: NotificationChannelType::class)]
    private NotificationChannelType $type;

    #[ORM\Column(length: 100)]
    private string $name;

    #[ORM\Column(options: ['default' => true])]
    private bool $enabled = true;

    /**
     * JSON of the channel's settings, encrypted with SecretBox under
     * configContext(), because webhook addresses and tokens are as good as
     * passwords. Empty for a channel that needs no settings.
     */
    #[ORM\Column(type: Types::TEXT)]
    private string $config = '';

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $events = [];

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSentAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastErrorAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(NotificationChannelType $type, string $name)
    {
        $this->id = Uuid::v7();
        $this->type = $type;
        $this->name = $name;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->setEvents(NotificationEvent::defaultsForNewChannel());
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function configContext(): string
    {
        return 'notification_channel:config:'.$this->id->toRfc4122();
    }

    public function getType(): NotificationChannelType
    {
        return $this->type;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): static
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function getEncryptedConfig(): string
    {
        return $this->config;
    }

    public function setEncryptedConfig(string $config): static
    {
        $this->config = $config;

        return $this;
    }

    /**
     * @return list<NotificationEvent>
     */
    public function getEvents(): array
    {
        return array_values(array_filter(array_map(
            static fn (string $event): ?NotificationEvent => NotificationEvent::tryFrom($event),
            $this->events,
        )));
    }

    /**
     * Account security events are left out: they never go to a channel.
     *
     * @param list<NotificationEvent> $events
     */
    public function setEvents(array $events): static
    {
        $values = [];
        foreach ($events as $event) {
            if ($event->isRoutable()) {
                $values[$event->value] = $event->value;
            }
        }
        sort($values);
        $this->events = array_values($values);

        return $this;
    }

    public function takes(NotificationEvent $event): bool
    {
        return $this->enabled && in_array($event->value, $this->events, true);
    }

    public function getLastSentAt(): ?\DateTimeImmutable
    {
        return $this->lastSentAt;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function getLastErrorAt(): ?\DateTimeImmutable
    {
        return $this->lastErrorAt;
    }

    public function recordSent(\DateTimeImmutable $at): static
    {
        $this->lastSentAt = $at;
        $this->lastError = null;
        $this->lastErrorAt = null;

        return $this;
    }

    public function recordError(\DateTimeImmutable $at, string $error): static
    {
        $this->lastError = $error;
        $this->lastErrorAt = $at;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
