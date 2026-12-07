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

    /**
     * True for an account security notification nobody has confirmed yet.
     */
    public bool $needsAcknowledgment = false;

    /**
     * Whether this sign-in may confirm it: only one older than the sign-in
     * that raised it can, so a stolen password cannot clear its own trace.
     */
    public bool $confirmableHere = true;
    public ?\DateTimeImmutable $createdAt = null;
    public ?\DateTimeImmutable $seenAt = null;
    public ?\DateTimeImmutable $acknowledgedAt = null;
}
