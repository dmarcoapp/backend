<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\DTO\Input\Notification\NotificationChannelInput;
use App\Entity\Notification\NotificationChannel;
use App\Enum\Notification\NotificationChannelType;
use App\Enum\Notification\NotificationEvent;

/**
 * Turns validated input into a notification channel.
 */
final readonly class NotificationChannelEditor
{
    public function __construct(
        private ChannelConfigs $configs,
    ) {}

    /**
     * @throws \InvalidArgumentException when the input misses what the channel needs
     */
    public function create(NotificationChannelInput $input): NotificationChannel
    {
        if (null === $input->type || null === $input->name || '' === trim($input->name)) {
            throw new \InvalidArgumentException('A new channel needs a type and a name.');
        }

        $channel = new NotificationChannel(NotificationChannelType::from($input->type), trim($input->name));
        $this->update($channel, $input, created: true);

        return $channel;
    }

    /**
     * @throws \InvalidArgumentException when the change leaves the channel incomplete
     */
    public function update(NotificationChannel $channel, NotificationChannelInput $input, bool $created = false): void
    {
        if (!$created && null !== $input->type && $input->type !== $channel->getType()->value) {
            throw new \InvalidArgumentException('The type of a channel cannot change. Add a new channel instead.');
        }

        if (null !== $input->name) {
            $channel->setName(trim($input->name));
        }
        if (null !== $input->enabled) {
            $channel->setEnabled($input->enabled);
        }
        if (null !== $input->events) {
            $channel->setEvents(array_map(static fn (string $event): NotificationEvent => NotificationEvent::from($event), $input->events));
        }

        // A new channel has its settings checked even when none were given,
        // so one that needs a topic or an address is not created without it.
        if (null !== $input->config || $created) {
            $this->configs->apply($channel, $input->config ?? []);
        }
    }
}
