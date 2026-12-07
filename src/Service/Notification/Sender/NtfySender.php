<?php

declare(strict_types=1);

namespace App\Service\Notification\Sender;

use App\Entity\Notification\Notification;
use App\Enum\Notification\NotificationSeverity;
use App\Service\Notification\ChannelConfigs;
use App\Service\Notification\NotificationLinks;

/**
 * Publishes to an ntfy topic, on ntfy.sh or a server of the operator's own.
 *
 * @see https://docs.ntfy.sh/publish/#publish-as-json
 */
final readonly class NtfySender
{
    // ntfy turns a longer message into an attachment.
    private const int MAX_MESSAGE_BYTES = 4000;

    public function __construct(
        private HttpDelivery $http,
        private NotificationLinks $links,
    ) {}

    /**
     * @param array<string, string> $config
     */
    public function send(array $config, Notification $notification): void
    {
        $payload = [
            'click' => $this->links->url($notification),
            'message' => mb_strcut(NotificationLinks::plainText($notification), 0, self::MAX_MESSAGE_BYTES),
            'priority' => match ($notification->getSeverity()) {
                NotificationSeverity::INFO => 3,
                NotificationSeverity::WARNING => 4,
                NotificationSeverity::CRITICAL => 5,
            },
            'tags' => [match ($notification->getSeverity()) {
                NotificationSeverity::INFO => 'information_source',
                NotificationSeverity::WARNING => 'warning',
                NotificationSeverity::CRITICAL => 'rotating_light',
            }],
            'title' => $notification->getTitle(),
            'topic' => $config['topic'] ?? '',
        ];

        $headers = ['Content-Type' => 'application/json'];
        if (isset($config['token'])) {
            $headers['Authorization'] = 'Bearer '.$config['token'];
        } elseif (isset($config['username'], $config['password'])) {
            $headers['Authorization'] = 'Basic '.base64_encode($config['username'].':'.$config['password']);
        }

        // Publishing as JSON goes to the server's root, the topic is in the body.
        $this->http->post(
            ($config['serverUrl'] ?? ChannelConfigs::NTFY_DEFAULT_SERVER).'/',
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $headers,
            'The ntfy server',
        );
    }
}
