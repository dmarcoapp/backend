<?php

declare(strict_types=1);

namespace App\DTO\Output\OAuth;

/**
 * What the dashboard shows the operator about an app asking to connect.
 */
final readonly class OAuthAuthorizationApi
{
    public function __construct(
        // The name the app gave itself, which nothing checks.
        public string $clientName,
        // Where the browser goes back to, which tells the operator who asks.
        public string $redirectHost,
        public bool $asksToWrite,
    ) {}
}
