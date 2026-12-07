<?php

declare(strict_types=1);

namespace App\Repository\Notification;

use App\Entity\Notification\NotificationChannel;
use App\Enum\Notification\NotificationChannelType;
use App\Enum\Notification\NotificationEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<NotificationChannel>
 */
class NotificationChannelRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, NotificationChannel::class);
    }

    /**
     * @return list<NotificationChannel>
     */
    public function findAllInOrder(): array
    {
        return $this->findBy([], ['createdAt' => 'ASC']);
    }

    /**
     * The enabled channels that take the event. Events are few and a JSON
     * column is queried differently on each database, so this filters in PHP.
     *
     * @return list<NotificationChannel>
     */
    public function findTaking(NotificationEvent $event): array
    {
        return array_values(array_filter(
            $this->findBy(['enabled' => true], ['createdAt' => 'ASC']),
            static fn (NotificationChannel $channel): bool => $channel->takes($event),
        ));
    }

    /**
     * @return list<NotificationChannel>
     */
    public function findByType(NotificationChannelType $type): array
    {
        return $this->findBy(['type' => $type], ['createdAt' => 'ASC']);
    }

    public function save(NotificationChannel $channel): void
    {
        $this->getEntityManager()->persist($channel);
        $this->getEntityManager()->flush();
    }

    public function delete(NotificationChannel $channel): void
    {
        $this->getEntityManager()->remove($channel);
        $this->getEntityManager()->flush();
    }
}
