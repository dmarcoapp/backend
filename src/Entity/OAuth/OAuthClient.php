<?php

declare(strict_types=1);

namespace App\Entity\OAuth;

use App\Repository\OAuth\OAuthClientRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * An app that registered itself to connect over OAuth, such as claude.ai.
 * Anyone may register one; it can do nothing until the operator allows it on
 * the dashboard. Every app is a public client, so it has no secret.
 */
#[ORM\Entity(repositoryClass: OAuthClientRepository::class)]
#[ORM\Table(name: 'oauth_client')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_client_client_id', fields: ['clientId'])]
class OAuthClient
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\Column(length: 64)]
    private string $clientId;

    /**
     * The name the app gave itself, which nothing checks.
     */
    #[ORM\Column(length: 100)]
    private string $name;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $redirectUris;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param list<string> $redirectUris
     */
    public function __construct(string $clientId, string $name, array $redirectUris)
    {
        $this->clientId = $clientId;
        $this->name = $name;
        $this->redirectUris = $redirectUris;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return list<string>
     */
    public function getRedirectUris(): array
    {
        return $this->redirectUris;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
