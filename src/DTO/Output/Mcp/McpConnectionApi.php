<?php

declare(strict_types=1);

namespace App\DTO\Output\Mcp;

use App\Enum\Mcp\McpTokenScope;

/**
 * An app the operator connected with OAuth.
 */
final readonly class McpConnectionApi
{
    public function __construct(
        public string $id,
        public string $name,
        public string $redirectHost,
        public McpTokenScope $scope,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $lastUsedAt,
    ) {}
}
