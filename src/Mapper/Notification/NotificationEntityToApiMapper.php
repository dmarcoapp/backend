<?php

declare(strict_types=1);

namespace App\Mapper\Notification;

use App\DTO\Output\Notification\NotificationApi;
use App\Entity\Notification\Notification;
use App\Security\Authentication\SignInSession;
use Symfonycasts\MicroMapper\AsMapper;
use Symfonycasts\MicroMapper\MapperInterface;

#[AsMapper(from: Notification::class, to: NotificationApi::class)]
final readonly class NotificationEntityToApiMapper implements MapperInterface
{
    public function __construct(
        private SignInSession $signInSession,
    ) {}

    #[\Override]
    public function load(object $from, string $toClass, array $context): NotificationApi
    {
        assert($from instanceof Notification);

        return new NotificationApi();
    }

    #[\Override]
    public function populate(object $from, object $to, array $context): object
    {
        $entity = $from;
        $dto = $to;

        assert($entity instanceof Notification);
        assert($dto instanceof NotificationApi);

        $deliveries = [];
        foreach ($entity->getDeliveries() as $channelId => $delivery) {
            $deliveries[] = ['channelId' => (string) $channelId] + $delivery;
        }

        $dto->id = $entity->getId()->toRfc4122();
        $dto->event = $entity->getEvent()->value;
        $dto->severity = $entity->getSeverity()->value;
        $dto->title = $entity->getTitle();
        $dto->body = $entity->getBody();
        $dto->facts = $entity->getFacts();
        $dto->linkPath = $entity->getLinkPath();
        $dto->details = $entity->getDetails();
        $dto->deliveries = $deliveries;
        $dto->needsAcknowledgment = $entity->needsAcknowledgment();
        $dto->confirmableHere = $this->signInSession->canConfirm($entity);
        $dto->createdAt = $entity->getCreatedAt();
        $dto->seenAt = $entity->getSeenAt();
        $dto->acknowledgedAt = $entity->getAcknowledgedAt();

        return $dto;
    }
}
