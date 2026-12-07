<?php

declare(strict_types=1);

namespace App\Security\Authentication;

use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTDecodedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Uid\Uuid;

/**
 * Carries the sign-in in every access token and refresh token it is given,
 * see SignInSession.
 */
final readonly class SignInSessionListener
{
    public function __construct(
        private SignInSession $signInSession,
        private RefreshTokenManagerInterface $refreshTokens,
        #[Autowire(param: 'gesdinet_jwt_refresh_token.token_parameter_name')]
        private string $refreshTokenParameter,
    ) {}

    #[AsEventListener(event: Events::JWT_CREATED)]
    public function onJwtCreated(JWTCreatedEvent $event): void
    {
        $payload = $event->getData();
        $payload[SignInSession::CLAIM] = $this->signInSession->enter();
        $event->setData($payload);
    }

    #[AsEventListener(event: Events::JWT_DECODED)]
    public function onJwtDecoded(JWTDecodedEvent $event): void
    {
        $session = $event->getPayload()[SignInSession::CLAIM] ?? null;
        if (is_string($session) && Uuid::isValid($session)) {
            $this->signInSession->enter($session);
        }
    }

    /**
     * After the refresh token bundle has made the refresh token of a sign-in
     * or a refresh, at its default priority of 0.
     */
    #[AsEventListener(event: Events::AUTHENTICATION_SUCCESS, priority: -10)]
    public function onAuthenticationSuccess(AuthenticationSuccessEvent $event): void
    {
        $value = $event->getData()[$this->refreshTokenParameter] ?? null;
        if (!is_string($value)) {
            return;
        }

        $refreshToken = $this->refreshTokens->get($value);
        if (null === $refreshToken) {
            return;
        }

        $this->signInSession->bind($refreshToken);
        $this->refreshTokens->save($refreshToken);
    }
}
