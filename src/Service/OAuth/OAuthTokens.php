<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Entity\OAuth\OAuthClient;
use App\Entity\OAuth\OAuthGrant;
use App\Enum\Mcp\McpTokenScope;
use App\Repository\OAuth\OAuthAuthorizationCodeRepository;
use App\Repository\OAuth\OAuthClientRepository;
use App\Repository\OAuth\OAuthGrantRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\String\ByteString;

/**
 * The token endpoint, and the check of the access tokens it issues. Access
 * tokens last an hour. Refresh tokens are rotated (OAuth 2.1, for public
 * clients): each works once, and a connection unused for 90 days ends. A
 * refresh token used a second time ends its connection (RFC 9700, 4.14.2):
 * either it was copied, or the app lost the answer to its refresh, and in
 * both cases connecting again is the safe way on.
 */
final readonly class OAuthTokens
{
    public const string ACCESS_TOKEN_PREFIX = 'dmarco_oat_';
    public const string REFRESH_TOKEN_PREFIX = 'dmarco_ort_';
    public const int ACCESS_TOKEN_LIFETIME = 3600;

    private const string REFRESH_TOKEN_LIFETIME = '+90 days';
    private const int TOKEN_LENGTH = 48;
    private const string LAST_USED_GRANULARITY = '-1 minute';

    public function __construct(
        private OAuthClientRepository $clients,
        private OAuthAuthorizationCodeRepository $codes,
        private OAuthGrantRepository $grants,
        private OAuthUrls $urls,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<array-key, mixed> $params the form the app posted
     *
     * @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string}
     *
     * @throws OAuthException
     */
    public function issue(array $params): array
    {
        $resource = self::param($params, 'resource');
        if (null !== $resource && !$this->urls->isOwnResource($resource)) {
            throw new OAuthException('invalid_target', 'DMARCo only gives tokens for its MCP endpoint.');
        }

        return match (self::param($params, 'grant_type')) {
            'authorization_code' => $this->exchangeCode($params),
            'refresh_token' => $this->refresh($params),
            null => throw new OAuthException('invalid_request', 'grant_type is required.'),
            default => throw new OAuthException('unsupported_grant_type', 'DMARCo supports authorization_code and refresh_token.'),
        };
    }

    /**
     * The connection an access token belongs to, while the token is valid.
     */
    public function authenticate(string $accessToken): ?OAuthGrant
    {
        if (!str_starts_with($accessToken, self::ACCESS_TOKEN_PREFIX)) {
            return null;
        }

        $grant = $this->grants->findOneByAccessTokenHash(hash('sha256', $accessToken));
        $now = self::now();
        if (null === $grant || $grant->getAccessTokenExpiresAt() <= $now) {
            return null;
        }

        $lastUsedAt = $grant->getLastUsedAt();
        if (null === $lastUsedAt || $lastUsedAt < $now->modify(self::LAST_USED_GRANULARITY)) {
            $grant->setLastUsedAt($now);
            $this->grants->save($grant);
        }

        return $grant;
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string}
     */
    private function exchangeCode(array $params): array
    {
        $client = $this->client($params);
        $value = self::param($params, 'code');
        $code = null === $value ? null : $this->codes->findOneByHash(hash('sha256', $value));

        // A code works once, so it is used up even when the rest is wrong.
        $now = self::now();
        if (null === $code || !$this->codes->consume($code) || $code->getExpiresAt() < $now || $code->getClient() !== $client) {
            throw self::invalidGrant('The code is not valid any more. Connect the app again.');
        }

        $redirectUri = self::param($params, 'redirect_uri');
        if (null !== $redirectUri && $redirectUri !== $code->getRedirectUri()) {
            throw self::invalidGrant('redirect_uri is not the one the code was given for.');
        }

        $verifier = self::param($params, 'code_verifier');
        if (null === $verifier || 1 !== preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier) || !hash_equals($code->getCodeChallenge(), self::s256($verifier))) {
            throw self::invalidGrant('The code_verifier does not match the code_challenge.');
        }

        $this->grants->deleteExpired($now);

        $accessToken = self::newToken(self::ACCESS_TOKEN_PREFIX);
        $refreshToken = self::newToken(self::REFRESH_TOKEN_PREFIX);
        $grant = new OAuthGrant(
            $client,
            $code->getScope(),
            hash('sha256', $accessToken),
            $now->modify(sprintf('+%d seconds', self::ACCESS_TOKEN_LIFETIME)),
            hash('sha256', $refreshToken),
            $now->modify(self::REFRESH_TOKEN_LIFETIME),
        );
        $this->grants->save($grant);

        return self::response($accessToken, $refreshToken, $grant->getScope());
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string}
     */
    private function refresh(array $params): array
    {
        $value = self::param($params, 'refresh_token');
        $hash = null === $value ? null : hash('sha256', $value);
        $grant = null === $hash ? null : $this->grants->findOneByRefreshTokenHash($hash);

        $reused = null === $hash || null !== $grant ? null : $this->grants->findOneByPreviousRefreshTokenHash($hash);
        if (null !== $reused) {
            throw $this->endReused($reused);
        }

        $now = self::now();
        if (null === $grant || $grant->getRefreshTokenExpiresAt() < $now) {
            throw self::invalidGrant('The refresh token is not valid any more. Connect the app again.');
        }

        $clientId = self::param($params, 'client_id');
        if (null !== $clientId && $clientId !== $grant->getClient()->getClientId()) {
            throw self::invalidGrant('The refresh token belongs to another app.');
        }

        $accessToken = self::newToken(self::ACCESS_TOKEN_PREFIX);
        $refreshToken = self::newToken(self::REFRESH_TOKEN_PREFIX);
        // Another refresh with the same token got there first: the token was
        // used twice after all.
        if (!$this->grants->rotate(
            $grant,
            (string) $hash,
            hash('sha256', $accessToken),
            $now->modify(sprintf('+%d seconds', self::ACCESS_TOKEN_LIFETIME)),
            hash('sha256', $refreshToken),
            $now->modify(self::REFRESH_TOKEN_LIFETIME),
        )) {
            throw $this->endReused($grant);
        }

        return self::response($accessToken, $refreshToken, $grant->getScope());
    }

    private function endReused(OAuthGrant $grant): OAuthException
    {
        $this->logger->warning('OAuth refresh token used twice, connection ended', [
            'app' => $grant->getClient()->getName(),
            'connectionId' => $grant->getId()?->toRfc4122(),
        ]);
        $this->grants->delete($grant);

        return self::invalidGrant('The refresh token was used before, so the connection ended. Connect the app again.');
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private function client(array $params): OAuthClient
    {
        $clientId = self::param($params, 'client_id');
        $client = null === $clientId ? null : $this->clients->findOneByClientId($clientId);

        return $client ?? throw new OAuthException('invalid_client', 'DMARCo does not know this app.', 401);
    }

    /**
     * @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string}
     */
    private static function response(string $accessToken, string $refreshToken, McpTokenScope $scope): array
    {
        return [
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TOKEN_LIFETIME,
            'refresh_token' => $refreshToken,
            'scope' => $scope->oauthScope(),
        ];
    }

    private static function invalidGrant(string $description): OAuthException
    {
        return new OAuthException('invalid_grant', $description);
    }

    private static function newToken(string $prefix): string
    {
        return $prefix.ByteString::fromRandom(self::TOKEN_LENGTH)->toString();
    }

    private static function s256(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * @param array<array-key, mixed> $params
     */
    private static function param(array $params, string $name): ?string
    {
        $value = $params[$name] ?? null;

        return is_string($value) && '' !== $value ? $value : null;
    }
}
