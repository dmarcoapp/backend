<?php

declare(strict_types=1);

namespace App\DTO\Output\Notification;

final class NotificationApi
{
    public string $id = '';
    public string $event = '';
    public string $severity = '';
    public string $title = '';
    public string $body = '';

    /**
     * @var list<array{label: string, value: string}>
     */
    public array $facts = [];

    /**
     * The dashboard path the notification leads to.
     */
    public ?string $linkPath = null;

    /**
     * A longer plain-text version, such as the whole weekly overview.
     */
    public ?string $details = null;

    /**
     * What became of sending it to each channel.
     *
     * @var list<array{channelId: string, channel: string, type: string, status: string, at: string, error: ?string}>
     */
    public array $deliveries = [];
    public ?\DateTimeImmutable $createdAt = null;
    public ?\DateTimeImmutable $seenAt = null;
}
