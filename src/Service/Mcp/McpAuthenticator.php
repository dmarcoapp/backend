<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Service\OAuth\OAuthTokens;

/**
 * Finds who a request to the MCP endpoint comes from, by its Authorization
 * header: an MCP token, or an access token from an app connected with OAuth.
 */
final readonly class McpAuthenticator
{
    public function __construct(
        private McpAccessTokens $tokens,
        private OAuthTokens $oauthTokens,
    ) {}

    public function authenticate(?string $authorization): ?McpCaller
    {
        $token = $this->tokens->authenticate($authorization);
        if (null !== $token) {
            return McpCaller::fromToken($token);
        }

        if (null === $authorization || 1 !== preg_match('/^Bearer\s+(\S+)$/D', trim($authorization), $matches)) {
            return null;
        }

        $grant = $this->oauthTokens->authenticate($matches[1]);

        return null === $grant ? null : McpCaller::fromGrant($grant);
    }
}
