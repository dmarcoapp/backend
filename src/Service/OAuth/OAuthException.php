<?php

declare(strict_types=1);

namespace App\Service\OAuth;

/**
 * An OAuth error, as RFC 6749 names them, with the description shown to the
 * app or the operator.
 */
final class OAuthException extends \RuntimeException
{
    public function __construct(
        public readonly string $error,
        string $description,
        public readonly int $status = 400,
        // Where the browser goes back to the app with the error. Only set once
        // the app and its redirect URI are known to be genuine.
        public readonly ?string $redirectTo = null,
    ) {
        parent::__construct($description);
    }

    /**
     * @return array{error: string, error_description: string}
     */
    public function toArray(): array
    {
        return ['error' => $this->error, 'error_description' => $this->getMessage()];
    }
}
