<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\Notification\Notification;
use App\Entity\Notification\NotificationChannel;
use App\Enum\Notification\NotificationChannelType;
use App\Enum\Notification\NotificationEvent;
use App\Enum\Notification\NotificationSeverity;
use App\Service\Notification\Sender\DiscordSender;
use App\Service\Notification\Sender\EmailSender;
use App\Service\Notification\Sender\NtfySender;
use App\Service\Notification\Sender\WebhookSender;
use App\Service\Security\UnreadableSecretException;

/**
 * Sends a notification to one channel, with the sender of its type.
 */
final readonly class ChannelSenders
{
    public function __construct(
        private ChannelConfigs $configs,
        private EmailSender $email,
        private NtfySender $ntfy,
        private DiscordSender $discord,
        private WebhookSender $webhook,
    ) {}

    /**
     * @throws ChannelDeliveryException
     */
    public function send(NotificationChannel $channel, Notification $notification): void
    {
        try {
            $config = $this->configs->read($channel);
        } catch (UnreadableSecretException) {
            throw new ChannelDeliveryException('The channel settings cannot be read with this APP_ENCRYPTION_KEY. Enter them again.');
        } catch (\LogicException $e) {
            throw new ChannelDeliveryException($e->getMessage());
        }

        match ($channel->getType()) {
            NotificationChannelType::EMAIL => $this->email->send($config, $notification),
            NotificationChannelType::NTFY => $this->ntfy->send($config, $notification),
            NotificationChannelType::DISCORD => $this->discord->send($config, $notification),
            NotificationChannelType::WEBHOOK => $this->webhook->send($config, $notification),
        };
    }

    /**
     * Sends a sample right away, so the settings page can tell whether the
     * channel works.
     *
     * @return null|string why it was not sent, or null when it was
     */
    public function test(NotificationChannel $channel): ?string
    {
        $sample = new Notification(
            NotificationEvent::MAILBOX_RECOVERED,
            NotificationSeverity::INFO,
            'DMARCo can reach this channel',
            sprintf('This is a test from DMARCo. Notifications you choose for "%s" will arrive like this.', $channel->getName()),
            [['label' => 'Channel', 'value' => $channel->getName()]],
            '/platform?tab=notifications',
        )->markTest();

        try {
            $this->send($channel, $sample);
        } catch (ChannelDeliveryException $e) {
            return $e->getMessage();
        }

        return null;
    }
}
