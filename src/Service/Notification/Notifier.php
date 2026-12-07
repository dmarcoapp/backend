<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\Notification\Notification;
use App\Entity\Notification\NotificationChannel;
use App\Enum\Notification\NotificationChannelType;
use App\Message\Notification\DeliverNotification;
use App\Repository\Notification\NotificationChannelRepository;
use App\Service\Platform\PlatformSettingsProvider;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Keeps a notification for the dashboard, and queues it for every channel
 * that takes its kind.
 */
final readonly class Notifier
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private NotificationChannelRepository $channels,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
        private PlatformSettingsProvider $settings,
    ) {}

    public function notify(Notification $notification): void
    {
        $channels = $notification->getEvent()->isRoutable() ? $this->channels->findTaking($notification->getEvent()) : [];

        // Without outgoing mail an email channel is left out rather than
        // marked failed on every notification. The dashboard says why.
        if (!$this->settings->isMailConfigured()) {
            $channels = array_values(array_filter(
                $channels,
                static fn (NotificationChannel $channel): bool => NotificationChannelType::EMAIL !== $channel->getType(),
            ));
        }
        foreach ($channels as $channel) {
            $notification->recordDelivery($channel, Notification::DELIVERY_PENDING);
        }

        // Saved before anything is queued, so the worker finds it.
        $this->entityManager->persist($notification);
        $this->entityManager->flush();

        $failed = false;
        foreach ($channels as $channel) {
            try {
                $this->messageBus->dispatch(new DeliverNotification($notification->getId()->toRfc4122(), $channel->getId()->toRfc4122()));
            } catch (\Throwable $e) {
                // The dashboard still has it, whatever the queue does.
                $this->logger->error('A notification could not be queued.', ['channel' => $channel->getId()->toRfc4122(), 'exception' => $e]);
                $notification->recordDelivery($channel, Notification::DELIVERY_FAILED, 'It could not be queued.');
                $failed = true;
            }
        }

        if ($failed) {
            $this->entityManager->flush();
        }
    }
}
