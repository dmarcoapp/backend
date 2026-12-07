<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gesdinet\JWTRefreshTokenBundle\Entity\RefreshToken as BaseRefreshToken;

#[ORM\Entity]
#[ORM\Table(name: 'refresh_tokens')]
class RefreshToken extends BaseRefreshToken
{
    // The sign-in this token continues, see SignInSession. Null for a token
    // from before sign-ins had ids.
    #[ORM\Column(type: Types::STRING, length: 36, nullable: true)]
    private ?string $signInSession = null;

    public function getSignInSession(): ?string
    {
        return $this->signInSession;
    }

    public function setSignInSession(?string $signInSession): static
    {
        $this->signInSession = $signInSession;

        return $this;
    }
}
