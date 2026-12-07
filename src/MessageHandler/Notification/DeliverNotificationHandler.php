<?php

declare(strict_types=1);

namespace App\MessageHandler\Notification;

use App\Entity\Notification\Notification;
use App\Entity\Notification\NotificationChannel;
use App\Message\Notification\DeliverNotification;
use App\Repository\Notification\NotificationChannelRepository;
use App\Repository\Notification\NotificationRepository;
use App\Service\Notification\ChannelDeliveryException;
use App\Service\Notification\ChannelSenders;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Sends a notification to a channel, and tries again later when the service
 * was busy or out of reach. The outcome is kept on the notification, where
 * the dashboard shows it, rather than left to the failed-message queue.
 */
#[AsMessageHandler]
final readonly class DeliverNotificationHandler
{
    public const int MAX_ATTEMPTS = 4;

    // Seconds to wait before the second, third and fourth attempt.
    private const array RETRY_DELAYS = [1 => 60, 2 => 300, 3 => 1800];
    private const int MAX_RETRY_AFTER = 3600;

    public function __construct(
        private NotificationRepository $notifications,
        private NotificationChannelRepository $channels,
        private ChannelSenders $senders,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(DeliverNotification $message): void
    {
        $notification = $this->notifications->find($message->notificationId);
        $channel = $this->channels->find($message->channelId);
        if (!$notification instanceof Notification || !$channel instanceof NotificationChannel) {
            return;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        if (!$channel->isEnabled()) {
            $notification->recordDelivery($channel, Notification::DELIVERY_FAILED, 'The channel was turned off before it was sent.');
            $this->entityManager->flush();

            return;
        }

        try {
            $this->senders->send($channel, $notification);
            $notification->recordDelivery($channel, Notification::DELIVERY_SENT);
            $channel->recordSent($now);
        } catch (ChannelDeliveryException $e) {
            $this->failed($message, $notification, $channel, $e, $now);
        } catch (\Throwable $e) {
            // A fault of DMARCo's own, such as a template that does not
            // render. Trying again gives the same, so it is kept as failed
            // here rather than left pending behind the failed-message queue.
            $this->logger->error('A notification could not be sent.', [
                'channel' => $channel->getId()->toRfc4122(),
                'exception' => $e,
            ]);
            $this->failed($message, $notification, $channel, new ChannelDeliveryException('DMARCo could not prepare it. The server log has the details.', previous: $e), $now);
        }

        $this->entityManager->flush();
    }

    private function failed(DeliverNotification $message, Notification $notification, NotificationChannel $channel, ChannelDeliveryException $e, \DateTimeImmutable $now): void
    {
        $channel->recordError($now, $e->getMessage());

        if (!$e->retryable || $message->attempt >= self::MAX_ATTEMPTS) {
            $notification->recordDelivery($channel, Notification::DELIVERY_FAILED, $e->getMessage());
            $this->logger->warning('A notification could not be sent.', [
                'attempt' => $message->attempt,
                'channel' => $channel->getId()->toRfc4122(),
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $delay = self::RETRY_DELAYS[$message->attempt] ?? self::RETRY_DELAYS[3];
        if (null !== $e->retryAfter) {
            $delay = max($delay, min($e->retryAfter, self::MAX_RETRY_AFTER));
        }

        $notification->recordDelivery($channel, Notification::DELIVERY_PENDING, $e->getMessage());
        $this->messageBus->dispatch(
            new DeliverNotification($message->notificationId, $message->channelId, $message->attempt + 1),
            [new DelayStamp($delay * 1000)],
        );
    }
}
