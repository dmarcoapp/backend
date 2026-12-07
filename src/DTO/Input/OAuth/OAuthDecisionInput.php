<?php

declare(strict_types=1);

namespace App\DTO\Input\OAuth;

use App\Enum\Mcp\McpTokenScope;
use OpenApi\Attributes as OA;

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
    #[OA\Property(
        description: 'The query of the authorization request, as the app sent it: response_type, client_id, redirect_uri, code_challenge, code_challenge_method, and state, scope or resource when given.',
        type: 'object',
        additionalProperties: new OA\AdditionalProperties(type: 'string'),
    )]
    public array $params = [];

    /**
     * The access the operator gives, or null to refuse.
     */
    public ?McpTokenScope $access = null;
}
