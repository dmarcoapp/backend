<?php

declare(strict_types=1);

namespace App\Controller\OAuth;

use App\Enum\Mcp\McpTokenScope;
use App\Service\OAuth\OAuthUrls;
use App\Service\Platform\PlatformSettingsProvider;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where OAuth clients learn how to connect to the MCP endpoint: its metadata
 * (RFC 9728) and the authorization server's (RFC 8414). Clients look for
 * them at the root of the domain, so Caddy passes /.well-known/oauth-* here
 * too. Whatever path follows the well-known name, there is one resource.
 */
final class OAuthMetadataController extends AbstractController
{
    public function __construct(
        private readonly PlatformSettingsProvider $settings,
        private readonly OAuthUrls $urls,
    ) {}

    #[OA\Get(summary: 'The metadata of the MCP endpoint, for OAuth clients (RFC 9728).')]
    #[OA\Response(response: 200, description: 'The metadata.')]
    #[OA\Response(response: 404, description: 'The MCP endpoint is off.')]
    #[OA\Tag(name: 'MCP')]
    #[Route('/.well-known/oauth-protected-resource{path}', name: 'app_oauth_protected_resource', requirements: ['path' => '(/.*)?'], defaults: ['path' => ''], methods: [Request::METHOD_GET])]
    public function protectedResource(): JsonResponse
    {
        $this->assertEnabled();

        return new JsonResponse([
            'resource' => $this->urls->resource(),
            'authorization_servers' => [$this->urls->issuer()],
            'scopes_supported' => [McpTokenScope::OAUTH_READ, McpTokenScope::OAUTH_WRITE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'DMARCo',
        ]);
    }

    #[OA\Get(summary: 'The metadata of the authorization server, for OAuth clients (RFC 8414).')]
    #[OA\Response(response: 200, description: 'The metadata.')]
    #[OA\Response(response: 404, description: 'The MCP endpoint is off.')]
    #[OA\Tag(name: 'MCP')]
    #[Route('/.well-known/oauth-authorization-server{path}', name: 'app_oauth_authorization_server', requirements: ['path' => '(/.*)?'], defaults: ['path' => ''], methods: [Request::METHOD_GET])]
    public function authorizationServer(): JsonResponse
    {
        $this->assertEnabled();

        return new JsonResponse([
            'issuer' => $this->urls->issuer(),
            'authorization_endpoint' => $this->urls->authorizationEndpoint(),
            'token_endpoint' => $this->urls->tokenEndpoint(),
            'registration_endpoint' => $this->urls->registrationEndpoint(),
            'scopes_supported' => [McpTokenScope::OAUTH_READ, McpTokenScope::OAUTH_WRITE],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            // Every app is a public client, held to PKCE instead of a secret.
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    private function assertEnabled(): void
    {
        if (!$this->settings->isMcpEnabled()) {
            throw new NotFoundHttpException('The MCP endpoint is off.');
        }
    }
}
