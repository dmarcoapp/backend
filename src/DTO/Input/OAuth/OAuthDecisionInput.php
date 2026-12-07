<?php

declare(strict_types=1);

namespace App\DTO\Input\OAuth;

use App\Enum\Mcp\McpTokenScope;

/**
 * The operator's answer to an app asking to connect.
 */
final class OAuthDecisionInput
{
    /**
     * The query of the authorization request, as the app sent it.
     *
     * @var array<array-key, mixed>
     */
    public array $params = [];

    /**
     * The access the operator gives, or null to refuse.
     */
    public ?McpTokenScope $access = null;
}
