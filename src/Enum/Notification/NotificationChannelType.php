<?php

declare(strict_types=1);

namespace App\Enum\Notification;

/**
 * Where a notification can be sent besides the dashboard, which keeps every
 * notification whatever the channels say.
 */
enum NotificationChannelType: string
{
    case EMAIL = 'email';
    case NTFY = 'ntfy';
    case DISCORD = 'discord';
    case WEBHOOK = 'webhook';
}
