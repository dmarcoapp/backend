<?php

declare(strict_types=1);

namespace App\Scheduler\Notification;

use App\Repository\Notification\NotificationRepository;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Notifications are kept for a year.
 */
#[AsPeriodicTask(frequency: '1 day', jitter: 3600)]
final readonly class ClearOldNotifications
{
    public const string RETENTION = '1 year';

    public function __construct(
        private NotificationRepository $notifications,
    ) {}

    public function __invoke(): void
    {
        $this->notifications->deleteOlderThan(new \DateTimeImmutable('-'.self::RETENTION, new \DateTimeZone('UTC')));
    }
}
