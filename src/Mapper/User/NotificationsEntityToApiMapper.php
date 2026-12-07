<?php

declare(strict_types=1);

namespace App\Mapper\User;

use App\DTO\Output\User\NotificationsApi;
use App\Entity\User\User;
use App\Enum\Notification\NotificationChannelType;
use App\Enum\Notification\NotificationEvent;
use App\Repository\Notification\NotificationChannelRepository;
use Symfonycasts\MicroMapper\AsMapper;
use Symfonycasts\MicroMapper\MapperInterface;

#[AsMapper(from: User::class, to: NotificationsApi::class)]
final readonly class NotificationsEntityToApiMapper implements MapperInterface
{
    public function __construct(
        private NotificationChannelRepository $channels,
    ) {}

    #[\Override]
    public function load(object $from, string $toClass, array $context): NotificationsApi
    {
        $entity = $from;

        assert($entity instanceof User);

        return new NotificationsApi();
    }

    #[\Override]
    public function populate(object $from, object $to, array $context): object
    {
        $entity = $from;
        $dto = $to;

        assert($entity instanceof User);
        assert($dto instanceof NotificationsApi);

        $dto->unusualNewLoginNotificationEnabled = $entity->isUnusualNewLoginNotificationEnabled();
        // The weekly overview now goes wherever channels send it; this says
        // whether email is one of them, as it did before channels.
        $dto->weeklyOverviewNotificationEnabled = array_any(
            $this->channels->findByType(NotificationChannelType::EMAIL),
            static fn ($channel): bool => $channel->takes(NotificationEvent::WEEKLY_OVERVIEW),
        );

        return $dto;
    }
}
