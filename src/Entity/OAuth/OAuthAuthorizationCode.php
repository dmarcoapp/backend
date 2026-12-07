<?php

declare(strict_types=1);

namespace App\Entity\OAuth;

use App\Enum\Mcp\McpTokenScope;
use App\Repository\OAuth\OAuthAuthorizationCodeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * What the operator allowed on the dashboard, until the app trades it for
 * tokens. It works once, for a few minutes, and only with the PKCE verifier
 * the app started with. Only a hash of the code is kept.
 */
#[ORM\Entity(repositoryClass: OAuthAuthorizationCodeRepository::class)]
#[ORM\Table(name: 'oauth_authorization_code')]
#[ORM\UniqueConstraint(name: 'uniq_oauth_authorization_code_hash', fields: ['codeHash'])]
class OAuthAuthorizationCode
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OAuthClient $client;

    #[ORM\Column(length: 64)]
    private string $codeHash;

    #[ORM\Column(type: Types::TEXT)]
    private string $redirectUri;

    #[ORM\Column(length: 128)]
    private string $codeChallenge;

    #[ORM\Column(length: 16, enumType: McpTokenScope::class)]
    private McpTokenScope $scope;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    public function __construct(OAuthClient $client, string $codeHash, string $redirectUri, string $codeChallenge, McpTokenScope $scope, \DateTimeImmutable $expiresAt)
    {
        $this->client = $client;
        $this->codeHash = $codeHash;
        $this->redirectUri = $redirectUri;
        $this->codeChallenge = $codeChallenge;
        $this->scope = $scope;
        $this->expiresAt = $expiresAt;
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getClient(): OAuthClient
    {
        return $this->client;
    }

    public function getCodeHash(): string
    {
        return $this->codeHash;
    }

    public function getRedirectUri(): string
    {
        return $this->redirectUri;
    }

    public function getCodeChallenge(): string
    {
        return $this->codeChallenge;
    }

    public function getScope(): McpTokenScope
    {
        return $this->scope;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }
}
