<?php

declare(strict_types=1);

namespace App\DTO\Output\Notification;

/**
 * What the dashboard header needs on every page: how many are unseen.
 */
final readonly class NotificationSummaryApi
{
    public function __construct(
        public int $unseen,
    ) {}
}
