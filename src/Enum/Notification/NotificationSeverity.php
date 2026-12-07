<?php

declare(strict_types=1);

namespace App\Enum\Notification;

enum NotificationSeverity: string
{
    case INFO = 'info';
    case WARNING = 'warning';
    case CRITICAL = 'critical';
}
