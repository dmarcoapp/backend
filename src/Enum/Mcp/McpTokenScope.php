<?php

declare(strict_types=1);

namespace App\Enum\Mcp;

/**
 * What an MCP token, or an app connected with OAuth, lets an assistant do.
 * Every one reads; read_write also gets the tools that change something.
 */
enum McpTokenScope: string
{
    case READ = 'read';
    case READ_WRITE = 'read_write';

    // The same two as OAuth scopes, for apps that connect with OAuth.
    public const string OAUTH_READ = 'dmarco:read';
    public const string OAUTH_WRITE = 'dmarco:write';

    public function canWrite(): bool
    {
        return self::READ_WRITE === $this;
    }

    /**
     * The scope string an OAuth token response reports.
     */
    public function oauthScope(): string
    {
        return self::READ_WRITE === $this ? self::OAUTH_READ.' '.self::OAUTH_WRITE : self::OAUTH_READ;
    }

    /**
     * Whether an OAuth scope string asks for the tools that change something.
     * Scopes DMARCo does not know, such as offline_access, are ignored.
     */
    public static function oauthAsksToWrite(?string $scope): bool
    {
        return in_array(self::OAUTH_WRITE, preg_split('/\s+/', trim((string) $scope)) ?: [], true);
    }
}
