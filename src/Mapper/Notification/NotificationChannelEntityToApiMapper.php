<?php

declare(strict_types=1);

namespace App\Mapper\Notification;

use App\DTO\Output\Notification\NotificationChannelApi;
use App\Entity\Notification\NotificationChannel;
use App\Enum\Notification\NotificationEvent;
use App\Service\Notification\ChannelConfigs;
use Symfonycasts\MicroMapper\AsMapper;
use Symfonycasts\MicroMapper\MapperInterface;

#[AsMapper(from: NotificationChannel::class, to: NotificationChannelApi::class)]
final readonly class NotificationChannelEntityToApiMapper implements MapperInterface
{
    public function __construct(
        private ChannelConfigs $configs,
    ) {}

    #[\Override]
    public function load(object $from, string $toClass, array $context): NotificationChannelApi
    {
        assert($from instanceof NotificationChannel);

        return new NotificationChannelApi();
    }

    #[\Override]
    public function populate(object $from, object $to, array $context): object
    {
        $entity = $from;
        $dto = $to;

        assert($entity instanceof NotificationChannel);
        assert($dto instanceof NotificationChannelApi);

        $dto->id = $entity->getId()->toRfc4122();
        $dto->type = $entity->getType()->value;
        $dto->name = $entity->getName();
        $dto->enabled = $entity->isEnabled();
        $dto->events = array_map(static fn (NotificationEvent $event): string => $event->value, $entity->getEvents());
        $dto->config = $this->configs->describe($entity);
        $dto->configUnreadable = !$this->configs->isReadable($entity);
        $dto->lastSentAt = $entity->getLastSentAt();
        $dto->lastError = $entity->getLastError();
        $dto->lastErrorAt = $entity->getLastErrorAt();
        $dto->createdAt = $entity->getCreatedAt();

        return $dto;
    }
}
