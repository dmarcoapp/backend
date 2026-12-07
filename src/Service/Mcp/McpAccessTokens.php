<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\Mcp\McpAccessToken;
use App\Enum\Mcp\McpTokenScope;
use App\Repository\Mcp\McpAccessTokenRepository;
use Symfony\Component\String\ByteString;

/**
 * Makes the tokens AI assistants sign in to the MCP endpoint with, and checks
 * the one a request brings. A token reads dmarco_mcp_<lookup id>_<secret>, so
 * it never passes for a report upload key. Only the lookup id and a hash of
 * the secret are stored.
 */
final readonly class McpAccessTokens
{
    public const string PREFIX = 'dmarco_mcp_';

    private const int LOOKUP_ID_LENGTH = 16;
    private const int SECRET_LENGTH = 40;
    private const string LOOKUP_ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    // An assistant calls several tools in a row, so a use is recorded once a
    // minute at most.
    private const string LAST_USED_GRANULARITY = '-1 minute';

    public function __construct(
        private McpAccessTokenRepository $repository,
    ) {}

    /**
     * @return array{McpAccessToken, string} the token, and its text to show once
     */
    public function create(string $name, McpTokenScope $scope = McpTokenScope::READ): array
    {
        $lookupId = ByteString::fromRandom(self::LOOKUP_ID_LENGTH, self::LOOKUP_ALPHABET)->toString();
        $secret = ByteString::fromRandom(self::SECRET_LENGTH)->toString();

        $token = new McpAccessToken($name, $lookupId, hash('sha256', $secret), $scope);
        $this->repository->save($token);

        return [$token, self::PREFIX.$lookupId.'_'.$secret];
    }

    /**
     * The token an Authorization header names, or null for anything else.
     */
    public function authenticate(?string $authorization): ?McpAccessToken
    {
        $pattern = sprintf('/^Bearer\s+%s([a-z0-9]{%d})_([A-Za-z0-9]{%d})$/D', self::PREFIX, self::LOOKUP_ID_LENGTH, self::SECRET_LENGTH);
        if (null === $authorization || 1 !== preg_match($pattern, trim($authorization), $matches)) {
            return null;
        }

        $token = $this->repository->findOneBy(['lookupId' => $matches[1]]);
        if (!$token instanceof McpAccessToken || !hash_equals($token->getSecretHash(), hash('sha256', $matches[2]))) {
            return null;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $lastUsedAt = $token->getLastUsedAt();
        if (null === $lastUsedAt || $lastUsedAt < $now->modify(self::LAST_USED_GRANULARITY)) {
            $token->setLastUsedAt($now);
            $this->repository->save($token);
        }

        return $token;
    }

    /**
     * What a token looks like without its secret, for telling tokens apart.
     */
    public static function preview(McpAccessToken $token): string
    {
        return self::PREFIX.$token->getLookupId().'_…';
    }
}
