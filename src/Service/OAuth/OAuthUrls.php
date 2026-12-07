<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The addresses OAuth clients are given. They come from the request, because
 * the backend is served under /api, which Caddy tells it in
 * X-Forwarded-Prefix, and from APP_FRONTEND_URL for the dashboard. The
 * issuer is the origin itself, since clients look for its metadata at the
 * root.
 */
final readonly class OAuthUrls
{
    public function __construct(
        private RequestStack $requestStack,
        #[Autowire(env: 'APP_FRONTEND_URL')]
        private string $dashboardUri,
    ) {}

    public function issuer(): string
    {
        return $this->request()->getSchemeAndHttpHost();
    }

    /**
     * The MCP endpoint, which is the resource every token is for.
     */
    public function resource(): string
    {
        return $this->apiBase().'/v1/mcp';
    }

    /**
     * Where the metadata of the MCP endpoint is, as RFC 9728 places it.
     */
    public function resourceMetadata(): string
    {
        $request = $this->request();

        return $request->getSchemeAndHttpHost().'/.well-known/oauth-protected-resource'.$request->getBaseUrl().'/v1/mcp';
    }

    /**
     * The page on the dashboard where the operator allows an app.
     */
    public function authorizationEndpoint(): string
    {
        return rtrim($this->dashboardUri, '/').'/oauth/authorize';
    }

    public function tokenEndpoint(): string
    {
        return $this->apiBase().'/v1/oauth/token';
    }

    public function registrationEndpoint(): string
    {
        return $this->apiBase().'/v1/oauth/register';
    }

    /**
     * Whether a resource parameter (RFC 8707) names the MCP endpoint. Scheme
     * and host are compared without case, and a default port or a trailing
     * slash makes no difference.
     */
    public function isOwnResource(string $resource): bool
    {
        $given = self::canonical($resource);

        return null !== $given && $given === self::canonical($this->resource());
    }

    private function apiBase(): string
    {
        $request = $this->request();

        return $request->getSchemeAndHttpHost().$request->getBaseUrl();
    }

    private function request(): Request
    {
        return $this->requestStack->getCurrentRequest() ?? throw new \LogicException('OAuth addresses are built from a request.');
    }

    private static function canonical(string $uri): ?string
    {
        $parts = parse_url($uri);
        if (false === $parts || !isset($parts['scheme'], $parts['host']) || isset($parts['fragment'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        if (('https' === $scheme && 443 === $port) || ('http' === $scheme && 80 === $port)) {
            $port = null;
        }

        return $scheme.'://'.strtolower($parts['host']).(null === $port ? '' : ':'.$port)
            .rtrim($parts['path'] ?? '', '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
