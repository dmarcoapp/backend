<?php

declare(strict_types=1);

namespace App\Controller\OAuth;

use App\Service\OAuth\OAuthClients;
use App\Service\OAuth\OAuthException;
use App\Service\OAuth\OAuthTokens;
use App\Service\Platform\PlatformSettingsProvider;
use App\Service\Security\ClientNetwork;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The endpoints OAuth clients call without a person: registration (RFC 7591)
 * and tokens. They sit outside the signed-in API, like the MCP endpoint, and
 * are there only while it is on.
 */
final class OAuthController extends AbstractController
{
    private const array NO_STORE = ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'];

    public function __construct(
        private readonly PlatformSettingsProvider $settings,
        private readonly OAuthClients $clients,
        private readonly OAuthTokens $tokens,
        private readonly RateLimiterFactoryInterface $oauthRegistrationLimiter,
        private readonly RateLimiterFactoryInterface $oauthRegistrationTotalLimiter,
        private readonly RateLimiterFactoryInterface $mcpLimiter,
    ) {}

    #[OA\Post(summary: 'Registers an app that connects to the MCP endpoint with OAuth (RFC 7591). Every app is a public client.')]
    #[OA\Response(response: 201, description: 'The registered app, with its client_id.')]
    #[OA\Response(response: 400, description: 'invalid_redirect_uri or invalid_client_metadata.')]
    #[OA\Response(response: 404, description: 'The MCP endpoint is off.')]
    #[OA\Response(response: 429, description: 'Too many registrations, from this address or in all.')]
    #[OA\Tag(name: 'MCP')]
    #[Route('/v1/oauth/register', name: 'app_oauth_register', methods: [Request::METHOD_POST])]
    public function register(Request $request): JsonResponse
    {
        $this->assertEnabled();
        // Per address, and in all, so that many addresses cannot fill the
        // database either.
        $this->throttle($this->oauthRegistrationLimiter, ClientNetwork::key($request->getClientIp()));
        $this->throttle($this->oauthRegistrationTotalLimiter, 'all');

        try {
            $metadata = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $metadata = null;
        }
        if (!is_array($metadata)) {
            return self::error(new OAuthException('invalid_client_metadata', 'The body must be a JSON object.'));
        }

        try {
            $client = $this->clients->register($metadata);
        } catch (OAuthException $exception) {
            return self::error($exception);
        }

        return new JsonResponse([
            'client_id' => $client->getClientId(),
            'client_id_issued_at' => $client->getCreatedAt()->getTimestamp(),
            'client_name' => $client->getName(),
            'redirect_uris' => $client->getRedirectUris(),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], Response::HTTP_CREATED, self::NO_STORE);
    }

    #[OA\Post(summary: 'The OAuth token endpoint: trades a code (with its PKCE verifier) or a refresh token for an access token to the MCP endpoint. The body is a form.')]
    #[OA\Response(response: 200, description: 'The access token and a new refresh token.')]
    #[OA\Response(response: 400, description: 'An OAuth error, such as invalid_grant.')]
    #[OA\Response(response: 404, description: 'The MCP endpoint is off.')]
    #[OA\Response(response: 429, description: 'Too many requests from this address.')]
    #[OA\Tag(name: 'MCP')]
    #[Route('/v1/oauth/token', name: 'app_oauth_token', methods: [Request::METHOD_POST])]
    public function token(Request $request): JsonResponse
    {
        $this->assertEnabled();
        // The same allowance as the MCP endpoint, which the app calls next.
        $this->throttle($this->mcpLimiter, $request->getClientIp() ?? 'unknown');

        try {
            return new JsonResponse($this->tokens->issue($request->request->all()), Response::HTTP_OK, self::NO_STORE);
        } catch (OAuthException $exception) {
            return self::error($exception);
        }
    }

    private function assertEnabled(): void
    {
        if (!$this->settings->isMcpEnabled()) {
            throw new NotFoundHttpException('The MCP endpoint is off.');
        }
    }

    private function throttle(RateLimiterFactoryInterface $limiter, string $key): void
    {
        $limit = $limiter->create($key)->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
    }

    private static function error(OAuthException $exception): JsonResponse
    {
        return new JsonResponse($exception->toArray(), $exception->status, self::NO_STORE);
    }
}
