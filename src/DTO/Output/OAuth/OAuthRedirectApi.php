<?php

declare(strict_types=1);

namespace App\DTO\Output\OAuth;

/**
 * Where the dashboard sends the browser back to the app.
 */
final readonly class OAuthRedirectApi
{
    public function __construct(
        public string $redirectTo,
    ) {}
}
