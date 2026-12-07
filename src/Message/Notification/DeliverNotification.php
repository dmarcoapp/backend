<?php

declare(strict_types=1);

namespace App\Message\Notification;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Sends one stored notification to one channel.
 */
#[AsMessage('async_low')]
final readonly class DeliverNotification
{
    public function __construct(
        public string $notificationId,
        public string $channelId,
        public int $attempt = 1,
    ) {}
}
