<?php

declare(strict_types=1);

namespace App\Service\Notification\Sender;

use App\Entity\Notification\Notification;
use App\Service\Notification\NotificationLinks;

/**
 * Posts the notification as JSON to any address, for Home Assistant, n8n, a
 * script, or a service DMARCo has no channel for.
 *
 * With a secret, the request carries X-DMARCo-Signature: sha256= and the
 * HMAC-SHA256 of "<X-DMARCo-Timestamp>.<body>", in hex, so the receiver can
 * tell the request came from here and is not an old one played again.
 */
final readonly class WebhookSender
{
    public const int PAYLOAD_VERSION = 1;

    public function __construct(
        private HttpDelivery $http,
        private NotificationLinks $links,
    ) {}

    /**
     * @param array<string, string> $config
     */
    public function send(array $config, Notification $notification): void
    {
        $body = json_encode($this->payload($notification), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) time();

        $headers = [
            'Content-Type' => 'application/json',
            'X-DMARCo-Delivery' => $notification->getId()->toRfc4122(),
            'X-DMARCo-Event' => self::event($notification),
            'X-DMARCo-Timestamp' => $timestamp,
        ];
        if (isset($config['secret'])) {
            $headers['X-DMARCo-Signature'] = 'sha256='.self::sign($config['secret'], $timestamp, $body);
        }

        $this->http->post($config['url'] ?? '', $body, $headers, 'The webhook');
    }

    public static function sign(string $secret, string $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    // A test says so, so that nothing acts on it as the kind it borrows.
    private static function event(Notification $notification): string
    {
        return $notification->isTest() ? 'test' : $notification->getEvent()->value;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Notification $notification): array
    {
        return [
            'body' => $notification->getBody(),
            'createdAt' => $notification->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'event' => self::event($notification),
            'facts' => $notification->getFacts(),
            'id' => $notification->getId()->toRfc4122(),
            'severity' => $notification->getSeverity()->value,
            'title' => $notification->getTitle(),
            'url' => $this->links->url($notification),
            'version' => self::PAYLOAD_VERSION,
        ];
    }
}
