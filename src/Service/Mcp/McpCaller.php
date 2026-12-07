<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\Mcp\McpAccessToken;
use App\Entity\OAuth\OAuthGrant;
use App\Enum\Mcp\McpTokenScope;

/**
 * Who a request to the MCP endpoint comes from: an MCP token, or an app the
 * operator connected with OAuth.
 */
final readonly class McpCaller
{
    public const string VIA_TOKEN = 'token';
    public const string VIA_OAUTH = 'oauth';

    /**
     * @param self::VIA_* $via
     */
    private function __construct(
        public string $id,
        public string $name,
        public McpTokenScope $scope,
        public string $via,
    ) {}

    public static function fromToken(McpAccessToken $token): self
    {
        return new self((string) $token->getId()?->toRfc4122(), $token->getName(), $token->getScope(), self::VIA_TOKEN);
    }

    public static function fromGrant(OAuthGrant $grant): self
    {
        return new self((string) $grant->getId()?->toRfc4122(), $grant->getClient()->getName(), $grant->getScope(), self::VIA_OAUTH);
    }
}
