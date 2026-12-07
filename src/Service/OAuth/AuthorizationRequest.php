<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Entity\OAuth\OAuthClient;

/**
 * An authorization request that passed every check, waiting for the operator.
 */
final readonly class AuthorizationRequest
{
    public function __construct(
        public OAuthClient $client,
        public string $redirectUri,
        public string $codeChallenge,
        public ?string $state,
        public bool $asksToWrite,
    ) {}
}
