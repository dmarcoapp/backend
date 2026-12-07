<?php

declare(strict_types=1);

namespace App\DTO\Output\Notification;

final class NotificationChannelApi
{
    public string $id = '';
    public string $type = '';
    public string $name = '';
    public bool $enabled = true;

    /**
     * @var list<string>
     */
    public array $events = [];

    /**
     * The settings that give nothing away. Secrets show only as whether they
     * are set, and webhook addresses are shortened.
     *
     * @var array<string, null|bool|string>
     */
    public array $config = [];

    /**
     * True when the stored settings were encrypted with another key.
     */
    public bool $configUnreadable = false;
    public ?\DateTimeImmutable $lastSentAt = null;
    public ?string $lastError = null;
    public ?\DateTimeImmutable $lastErrorAt = null;
    public ?\DateTimeImmutable $createdAt = null;
}
