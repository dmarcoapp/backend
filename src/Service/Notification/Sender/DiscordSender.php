<?php

declare(strict_types=1);

namespace App\Service\Notification\Sender;

use App\Entity\Notification\Notification;
use App\Enum\Notification\NotificationSeverity;
use App\Service\Notification\NotificationLinks;

/**
 * Posts to a Discord channel through its webhook, as one embed.
 *
 * @see https://discord.com/developers/docs/resources/webhook#execute-webhook
 */
final readonly class DiscordSender
{
    public function __construct(
        private HttpDelivery $http,
        private NotificationLinks $links,
    ) {}

    /**
     * @param array<string, string> $config
     */
    public function send(array $config, Notification $notification): void
    {
        $fields = [];
        foreach (array_slice($notification->getFacts(), 0, 25) as $fact) {
            $fields[] = [
                'inline' => true,
                'name' => mb_substr($fact['label'], 0, 256),
                'value' => mb_substr('' === $fact['value'] ? '-' : $fact['value'], 0, 1024),
            ];
        }

        $payload = [
            // A domain or mailbox name could read as @everyone, which must not
            // ping a whole server.
            'allowed_mentions' => ['parse' => []],
            'embeds' => [[
                'color' => match ($notification->getSeverity()) {
                    NotificationSeverity::INFO => 0x2563EB,
                    NotificationSeverity::WARNING => 0xD97706,
                    NotificationSeverity::CRITICAL => 0xDC2626,
                },
                'description' => mb_substr($notification->getBody(), 0, 4096),
                'fields' => $fields,
                'footer' => ['text' => 'DMARCo'],
                'timestamp' => $notification->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'title' => mb_substr($notification->getTitle(), 0, 256),
                'url' => $this->links->url($notification),
            ]],
            'username' => 'DMARCo',
        ];

        $this->http->post(
            $config['webhookUrl'] ?? '',
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ['Content-Type' => 'application/json'],
            'Discord',
        );
    }
}
