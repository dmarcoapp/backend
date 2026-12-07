<?php

declare(strict_types=1);

namespace App\Repository\OAuth;

use App\Entity\OAuth\OAuthGrant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * @extends ServiceEntityRepository<OAuthGrant>
 */
class OAuthGrantRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthGrant::class);
    }

    public function save(OAuthGrant $grant): void
    {
        $this->getEntityManager()->persist($grant);
        $this->getEntityManager()->flush();
    }

    public function delete(OAuthGrant $grant): void
    {
        $this->getEntityManager()->remove($grant);
        $this->getEntityManager()->flush();
    }

    /**
     * Gives the connection new tokens, if its refresh token is still the one
     * the app sent, and remembers that one as used. The check and the change
     * are one statement, so of two refreshes with the same token at the same
     * time only one gets through.
     */
    public function rotate(OAuthGrant $grant, string $refreshTokenHash, string $newAccessTokenHash, \DateTimeImmutable $accessTokenExpiresAt, string $newRefreshTokenHash, \DateTimeImmutable $refreshTokenExpiresAt): bool
    {
        $updated = $this->getEntityManager()->createQuery(sprintf(
            'UPDATE %s g SET g.accessTokenHash = :accessTokenHash, g.accessTokenExpiresAt = :accessTokenExpiresAt, g.previousRefreshTokenHash = :refreshTokenHash, g.refreshTokenHash = :newRefreshTokenHash, g.refreshTokenExpiresAt = :refreshTokenExpiresAt WHERE g.id = :id AND g.refreshTokenHash = :refreshTokenHash',
            OAuthGrant::class,
        ))
            ->setParameter('accessTokenHash', $newAccessTokenHash)
            ->setParameter('accessTokenExpiresAt', $accessTokenExpiresAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('refreshTokenHash', $refreshTokenHash)
            ->setParameter('newRefreshTokenHash', $newRefreshTokenHash)
            ->setParameter('refreshTokenExpiresAt', $refreshTokenExpiresAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $grant->getId(), UuidType::NAME)
            ->execute()
        ;
        if (1 !== $updated) {
            return false;
        }

        $this->getEntityManager()->refresh($grant);

        return true;
    }

    public function findOneByAccessTokenHash(string $hash): ?OAuthGrant
    {
        return $this->findOneBy(['accessTokenHash' => $hash]);
    }

    public function findOneByRefreshTokenHash(string $hash): ?OAuthGrant
    {
        return $this->findOneBy(['refreshTokenHash' => $hash]);
    }

    public function findOneByPreviousRefreshTokenHash(string $hash): ?OAuthGrant
    {
        return $this->findOneBy(['previousRefreshTokenHash' => $hash]);
    }

    /**
     * The apps connected now, oldest first.
     *
     * @return list<OAuthGrant>
     */
    public function findActive(\DateTimeImmutable $now): array
    {
        // @var list<OAuthGrant>
        return $this->createQueryBuilder('g')
            ->addSelect('c')
            ->join('g.client', 'c')
            ->where('g.refreshTokenExpiresAt > :now')
            ->setParameter('now', $now)
            ->orderBy('g.createdAt', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Removes the connections whose refresh token ran out, which nothing can
     * use any more.
     */
    public function deleteExpired(\DateTimeImmutable $now): void
    {
        $this->getEntityManager()->createQuery(sprintf('DELETE FROM %s g WHERE g.refreshTokenExpiresAt < :now', OAuthGrant::class))
            ->setParameter('now', $now)
            ->execute()
        ;
    }
}
