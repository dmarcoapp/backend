<?php

declare(strict_types=1);

namespace App\Entity\OAuth;

use App\Enum\Mcp\McpTokenScope;
use App\Repository\OAuth\OAuthGrantRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * An app the operator connected: the access it was given, and the pair of
 * tokens it holds now. Each refresh replaces both, so a refresh token works
 * once, and the one it replaced is remembered: if that comes back, someone
 * has a copy, and the connection ends. Only hashes of the tokens are kept.
 */
#[ORM\Entity(repositoryClass: OAuthGrantRepository::class)]
#[ORM\Table(name: 'oauth_grant')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_grant_access_token', fields: ['accessTokenHash'])]
#[ORM\UniqueConstraint(name: 'uniq_oauth_grant_refresh_token', fields: ['refreshTokenHash'])]
#[ORM\Index(name: 'idx_oauth_grant_previous_refresh_token', fields: ['previousRefreshTokenHash'])]
class OAuthGrant
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OAuthClient $client;

    #[ORM\Column(length: 16, enumType: McpTokenScope::class)]
    private McpTokenScope $scope;

    #[ORM\Column(length: 64)]
    private string $accessTokenHash;

    #[ORM\Column]
    private \DateTimeImmutable $accessTokenExpiresAt;

    #[ORM\Column(length: 64)]
    private string $refreshTokenHash;

    #[ORM\Column]
    private \DateTimeImmutable $refreshTokenExpiresAt;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $previousRefreshTokenHash = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(OAuthClient $client, McpTokenScope $scope, string $accessTokenHash, \DateTimeImmutable $accessTokenExpiresAt, string $refreshTokenHash, \DateTimeImmutable $refreshTokenExpiresAt)
    {
        $this->client = $client;
        $this->scope = $scope;
        $this->accessTokenHash = $accessTokenHash;
        $this->accessTokenExpiresAt = $accessTokenExpiresAt;
        $this->refreshTokenHash = $refreshTokenHash;
        $this->refreshTokenExpiresAt = $refreshTokenExpiresAt;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getClient(): OAuthClient
    {
        return $this->client;
    }

    public function getScope(): McpTokenScope
    {
        return $this->scope;
    }

    public function getAccessTokenHash(): string
    {
        return $this->accessTokenHash;
    }

    public function getAccessTokenExpiresAt(): \DateTimeImmutable
    {
        return $this->accessTokenExpiresAt;
    }

    public function getRefreshTokenHash(): string
    {
        return $this->refreshTokenHash;
    }

    public function getPreviousRefreshTokenHash(): ?string
    {
        return $this->previousRefreshTokenHash;
    }

    public function getRefreshTokenExpiresAt(): \DateTimeImmutable
    {
        return $this->refreshTokenExpiresAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function setLastUsedAt(\DateTimeImmutable $lastUsedAt): static
    {
        $this->lastUsedAt = $lastUsedAt;

        return $this;
    }
}
