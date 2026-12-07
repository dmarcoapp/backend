<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Entity\OAuth\OAuthAuthorizationCode;
use App\Enum\Mcp\McpTokenScope;
use App\Repository\OAuth\OAuthAuthorizationCodeRepository;
use App\Repository\OAuth\OAuthClientRepository;
use Symfony\Component\String\ByteString;

/**
 * The authorization endpoint (OAuth 2.1), whose page is on the dashboard. It
 * checks the request an app sent the operator's browser with, and once the
 * operator decides, gives the address to send the browser back to.
 */
final readonly class OAuthAuthorizations
{
    private const string CODE_LIFETIME = '+10 minutes';
    private const int CODE_LENGTH = 48;

    public function __construct(
        private OAuthClientRepository $clientRepository,
        private OAuthClients $clients,
        private OAuthAuthorizationCodeRepository $codes,
        private OAuthUrls $urls,
    ) {}

    /**
     * @param array<array-key, mixed> $params the query of the authorization request
     *
     * @throws OAuthException with redirectTo once the app and its address are
     *                        known, since from then on the app hears of the error
     */
    public function validate(array $params): AuthorizationRequest
    {
        $clientId = self::param($params, 'client_id');
        $client = null === $clientId ? null : $this->clientRepository->findOneByClientId($clientId);
        if (null === $client) {
            throw new OAuthException('invalid_client', 'DMARCo does not know this app. Remove it in the app, and connect it again.');
        }

        $redirectUri = $this->clients->redirectUriFor($client, self::param($params, 'redirect_uri'));
        if (null === $redirectUri) {
            throw new OAuthException('invalid_request', 'The app wants the answer sent to an address it did not register.');
        }

        $state = self::param($params, 'state');
        $fail = fn (string $error, string $description): OAuthException => new OAuthException($error, $description, redirectTo: $this->redirect($redirectUri, [
            'error' => $error,
            'error_description' => $description,
            'state' => $state,
        ]));

        if ('code' !== self::param($params, 'response_type')) {
            throw $fail('unsupported_response_type', 'DMARCo only answers with a code.');
        }

        // The challenge is a base64url SHA-256, which is always 43 characters.
        $challenge = self::param($params, 'code_challenge');
        if (null === $challenge || 'S256' !== self::param($params, 'code_challenge_method') || 1 !== preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge)) {
            throw $fail('invalid_request', 'A PKCE code_challenge with the S256 method is required.');
        }

        $resource = self::param($params, 'resource');
        if (null !== $resource && !$this->urls->isOwnResource($resource)) {
            throw $fail('invalid_target', 'DMARCo only gives tokens for its MCP endpoint.');
        }

        return new AuthorizationRequest($client, $redirectUri, $challenge, $state, McpTokenScope::oauthAsksToWrite(self::param($params, 'scope')));
    }

    /**
     * Issues a code for the access the operator chose, which may differ from
     * what the app asked for.
     */
    public function approve(AuthorizationRequest $request, McpTokenScope $scope): string
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->codes->deleteExpired($now);

        $code = ByteString::fromRandom(self::CODE_LENGTH)->toString();
        $this->codes->save(new OAuthAuthorizationCode(
            $request->client,
            hash('sha256', $code),
            $request->redirectUri,
            $request->codeChallenge,
            $scope,
            $now->modify(self::CODE_LIFETIME),
        ));

        return $this->redirect($request->redirectUri, ['code' => $code, 'state' => $request->state]);
    }

    public function deny(AuthorizationRequest $request): string
    {
        return $this->redirect($request->redirectUri, [
            'error' => 'access_denied',
            'error_description' => 'The operator did not allow the app.',
            'state' => $request->state,
        ]);
    }

    /**
     * The answer carries the issuer (RFC 9207), so an app talking to several
     * servers can tell whose answer it is.
     *
     * @param array<string, null|string> $params
     */
    private function redirect(string $uri, array $params): string
    {
        $params['iss'] = $this->urls->issuer();
        $query = http_build_query(array_filter($params, static fn (?string $value): bool => null !== $value), '', '&', PHP_QUERY_RFC3986);

        return $uri.(str_contains($uri, '?') ? '&' : '?').$query;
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
