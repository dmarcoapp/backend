<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\Notification\Notification;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns the dashboard path of a notification into an address a phone or a
 * chat can open.
 */
final readonly class NotificationLinks
{
    public function __construct(
        #[Autowire(env: 'APP_FRONTEND_URL')]
        private string $frontendUrl,
    ) {}

    public function url(Notification $notification): string
    {
        return rtrim($this->frontendUrl, '/').($notification->getLinkPath() ?? '/notifications');
    }

    /**
     * The body and the facts as plain text, for channels without layout.
     */
    public static function plainText(Notification $notification): string
    {
        $lines = [$notification->getBody()];
        if ([] !== $notification->getFacts()) {
            $lines[] = '';
            foreach ($notification->getFacts() as $fact) {
                $lines[] = $fact['label'].': '.$fact['value'];
            }
        }

        return implode("\n", $lines);
    }
}
