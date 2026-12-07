<?php

declare(strict_types=1);

namespace App\Repository\OAuth;

use App\Entity\OAuth\OAuthAuthorizationCode;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthAuthorizationCode>
 */
class OAuthAuthorizationCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthAuthorizationCode::class);
    }

    public function save(OAuthAuthorizationCode $code): void
    {
        $this->getEntityManager()->persist($code);
        $this->getEntityManager()->flush();
    }

    public function findOneByHash(string $codeHash): ?OAuthAuthorizationCode
    {
        return $this->findOneBy(['codeHash' => $codeHash]);
    }

    /**
     * Deletes the code, and tells whether this call was the one that did, so
     * two requests racing with the same code cannot both use it.
     */
    public function consume(OAuthAuthorizationCode $code): bool
    {
        $deleted = $this->getEntityManager()->createQuery(sprintf('DELETE FROM %s c WHERE c.id = :id', OAuthAuthorizationCode::class))
            ->setParameter('id', $code->getId(), 'uuid')
            ->execute()
        ;

        return 1 === $deleted;
    }

    public function deleteExpired(\DateTimeImmutable $now): void
    {
        $this->getEntityManager()->createQuery(sprintf('DELETE FROM %s c WHERE c.expiresAt < :now', OAuthAuthorizationCode::class))
            ->setParameter('now', $now)
            ->execute()
        ;
    }
}
