<?php

declare(strict_types=1);

namespace App\DTO\Output\Notification;

final readonly class NotificationEventApi
{
    public function __construct(
        public string $event,
        public string $label,
        public string $description,
        // Whether a channel can take it. Account security notifications go
        // only to the account's email address and the dashboard.
        public bool $routable,
    ) {}
}
