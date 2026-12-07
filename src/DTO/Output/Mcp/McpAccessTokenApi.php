<?php

declare(strict_types=1);

namespace App\DTO\Output\Mcp;

use App\Enum\Mcp\McpTokenScope;

final readonly class McpAccessTokenApi
{
    public function __construct(
        public string $id,
        public string $name,
        public string $preview,
        public McpTokenScope $scope,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $lastUsedAt,
        // Only in the answer that made the token, and never again.
        public ?string $token = null,
    ) {}
}
