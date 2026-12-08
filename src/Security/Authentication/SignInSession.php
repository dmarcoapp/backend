<?php

declare(strict_types=1);

namespace App\Security\Authentication;

use App\Entity\RefreshToken;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use Gesdinet\JWTRefreshTokenBundle\Security\Http\Authenticator\Token\PostRefreshTokenAuthenticationToken;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Names each sign-in, so that one sign-in can be told apart from another.
 *
 * A sign-in gets a UUIDv7 when the password is checked, and keeps it in every
 * access token it is given, through refreshes and a password change, until it
 * is signed out.
 *
 * A token from before this existed carries no id.
 */
final readonly class SignInSession
{
    public const string CLAIM = 'sid';

    private const string ATTRIBUTE = '_sign_in_session';

    public function __construct(
        private RequestStack $requestStack,
        private TokenStorageInterface $tokenStorage,
        #[Autowire(param: 'gesdinet_jwt_refresh_token.ttl')]
        private int $refreshTokenTtl,
    ) {}

    /**
     * The sign-in this request belongs to, or null outside one, and for a
     * token from before sign-ins had ids.
     */
    public function current(): ?string
    {
        $value = $this->requestStack->getMainRequest()?->attributes->get(self::ATTRIBUTE);

        return is_string($value) ? $value : null;
    }

    /**
     * Gives a refresh token the sign-in of this request, so the access tokens
     * it mints later carry it too.
     */
    public function bind(RefreshTokenInterface $refreshToken): void
    {
        $current = $this->current();
        if ($refreshToken instanceof RefreshToken && null !== $current) {
            $refreshToken->setSignInSession($current);
        }
    }

    /**
     * Makes this request part of a sign-in: the one its access token names,
     * or the one a refresh continues, or else a new one.
     */
    public function enter(?string $session = null): string
    {
        $session ??= $this->current() ?? $this->fromRefreshToken() ?? Uuid::v7()->toRfc4122();
        $this->requestStack->getMainRequest()?->attributes->set(self::ATTRIBUTE, $session);

        return $session;
    }

    /**
     * The sign-in a refresh continues. A refresh token from before sign-ins
     * had ids gets one dated when it was issued.
     */
    private function fromRefreshToken(): ?string
    {
        $token = $this->tokenStorage->getToken();
        if (!$token instanceof PostRefreshTokenAuthenticationToken) {
            return null;
        }

        $refreshToken = $token->getRefreshToken();
        if ($refreshToken instanceof RefreshToken && null !== $refreshToken->getSignInSession()) {
            return $refreshToken->getSignInSession();
        }

        $validUntil = $refreshToken->getValid();
        if (!$validUntil instanceof \DateTimeInterface) {
            return null;
        }
        $issuedAt = \DateTimeImmutable::createFromInterface($validUntil)->modify(sprintf('-%d seconds', $this->refreshTokenTtl));

        return new UuidV7(UuidV7::generate($issuedAt))->toRfc4122();
    }
}
