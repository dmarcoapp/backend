<?php

declare(strict_types=1);

namespace App\Repository\Notification;

use App\DTO\Input\Common\Pagination;
use App\Entity\Notification\Notification;
use App\Enum\Notification\NotificationEvent;
use App\Repository\PaginationAwareTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Notification>
 */
class NotificationRepository extends ServiceEntityRepository
{
    use PaginationAwareTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Notification::class);
    }

    /**
     * Newest first, unless another order is asked for.
     */
    public function getPaginated(Pagination $pagination, bool $unseenOnly): Paginator
    {
        $queryBuilder = $this->createQueryBuilder('n');
        if ($unseenOnly) {
            $queryBuilder->andWhere('n.seenAt IS NULL');
        }

        if ([] === $pagination->sort) {
            $pagination = new Pagination(
                page: $pagination->page,
                pageSize: $pagination->pageSize,
                filter: $pagination->filter,
                sort: ['createdAt' => 'desc'],
            );
        }

        return $this->paginate($pagination, $queryBuilder);
    }

    public function countUnseen(): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->andWhere('n.seenAt IS NULL')
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * The account security notifications the operator has not confirmed yet,
     * oldest first.
     *
     * @return list<Notification>
     */
    public function findUnacknowledged(): array
    {
        $events = array_values(array_filter(
            NotificationEvent::cases(),
            static fn (NotificationEvent $event): bool => $event->isAccountSecurity(),
        ));

        // @var list<Notification>
        return $this->createQueryBuilder('n')
            ->andWhere('n.event IN (:events)')
            ->andWhere('n.acknowledgedAt IS NULL')
            ->setParameter('events', array_map(static fn (NotificationEvent $event): string => $event->value, $events))
            ->orderBy('n.createdAt', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Marks everything up to and including the given notification seen, so a
     * notification that arrived after the list was loaded stays unseen.
     */
    public function markSeenUpTo(Notification $last, \DateTimeImmutable $at): int
    {
        return (int) $this->createQueryBuilder('n')
            ->update()
            ->set('n.seenAt', ':at')
            ->andWhere('n.seenAt IS NULL')
            ->andWhere('n.createdAt <= :until')
            ->setParameter('at', $at)
            ->setParameter('until', $last->getCreatedAt())
            ->getQuery()
            ->execute()
        ;
    }

    public function deleteOlderThan(\DateTimeImmutable $threshold): int
    {
        return (int) $this->createQueryBuilder('n')
            ->delete()
            ->andWhere('n.createdAt < :threshold')
            ->setParameter('threshold', $threshold)
            ->getQuery()
            ->execute()
        ;
    }

    public function save(Notification $notification): void
    {
        $this->getEntityManager()->persist($notification);
        $this->getEntityManager()->flush();
    }
}
