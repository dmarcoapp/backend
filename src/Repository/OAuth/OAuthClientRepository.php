<?php

declare(strict_types=1);

namespace App\Repository\OAuth;

use App\Entity\OAuth\OAuthAuthorizationCode;
use App\Entity\OAuth\OAuthClient;
use App\Entity\OAuth\OAuthGrant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthClient>
 */
class OAuthClientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthClient::class);
    }

    public function save(OAuthClient $client): void
    {
        $this->getEntityManager()->persist($client);
        $this->getEntityManager()->flush();
    }

    public function findOneByClientId(string $clientId): ?OAuthClient
    {
        return $this->findOneBy(['clientId' => $clientId]);
    }

    /**
     * Removes the apps registered before $cutoff that hold no code and no
     * connection: ones the operator never allowed, or disconnected since.
     */
    public function deleteUnusedRegisteredBefore(\DateTimeImmutable $cutoff): int
    {
        $result = $this->getEntityManager()->createQuery(sprintf(
            'DELETE FROM %s c WHERE c.createdAt < :cutoff AND NOT EXISTS (SELECT g.id FROM %s g WHERE g.client = c) AND NOT EXISTS (SELECT a.id FROM %s a WHERE a.client = c)',
            OAuthClient::class,
            OAuthGrant::class,
            OAuthAuthorizationCode::class,
        ))->setParameter('cutoff', $cutoff)->execute();

        return is_int($result) ? $result : 0;
    }
}
