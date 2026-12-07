<?php

declare(strict_types=1);

namespace App\Controller\Mcp;

use App\DTO\Input\Mcp\McpAccessTokenInput;
use App\DTO\Output\Mcp\McpAccessTokenApi;
use App\Entity\Mcp\McpAccessToken;
use App\Entity\User\User;
use App\Repository\Mcp\McpAccessTokenRepository;
use App\Service\Mcp\McpAccessTokens;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The tokens AI assistants sign in to the MCP endpoint with. The endpoint
 * itself is switched on and off with mcpEnabled in the platform settings.
 */
#[IsGranted(User::ROLE)]
final class McpTokenController extends AbstractController
{
    public function __construct(
        private readonly McpAccessTokens $tokens,
        private readonly McpAccessTokenRepository $repository,
    ) {}

    #[OA\Get(summary: 'Lists the MCP tokens. Their secrets are not kept, so they are not shown.', security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'The tokens.', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: new Model(type: McpAccessTokenApi::class))))]
    #[OA\Tag(name: 'MCP')]
    #[Route('/v1/platform/mcp/tokens', name: 'app_mcp_token_list', methods: [Request::METHOD_GET])]
    public function list(): JsonResponse
    {
        return new JsonResponse(array_map(
            static fn (McpAccessToken $token): McpAccessTokenApi => self::tokenApi($token),
            $this->repository->findBy([], ['createdAt' => 'ASC']),
        ));
    }

    #[OA\Post(summary: 'Makes an MCP token: "read" (the default) or "read_write", which also gets the tools that change something. The answer holds it, shown this once.', security: [['Bearer' => []]])]
    #[OA\Response(response: 201, description: 'The token, with its secret.', content: new Model(type: McpAccessTokenApi::class))]
    #[OA\Tag(name: 'MCP')]
    #[Route('/v1/platform/mcp/tokens', name: 'app_mcp_token_create', methods: [Request::METHOD_POST])]
    public function create(
        #[MapRequestPayload]
        McpAccessTokenInput $input,
    ): JsonResponse {
        [$token, $secret] = $this->tokens->create(trim((string) $input->name), $input->scope);

        return new JsonResponse(self::tokenApi($token, $secret), Response::HTTP_CREATED);
    }

    #[OA\Delete(summary: 'Revokes an MCP token. Requests with it are refused from then on.', security: [['Bearer' => []]])]
    #[OA\Response(response: 204, description: 'Revoked.')]
    #[OA\Tag(name: 'MCP')]
    #[Route('/v1/platform/mcp/tokens/{token}', name: 'app_mcp_token_delete', methods: [Request::METHOD_DELETE])]
    public function delete(McpAccessToken $token): Response
    {
        $this->repository->delete($token);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private static function tokenApi(McpAccessToken $token, ?string $secret = null): McpAccessTokenApi
    {
        return new McpAccessTokenApi(
            (string) $token->getId()?->toRfc4122(),
            $token->getName(),
            McpAccessTokens::preview($token),
            $token->getScope(),
            $token->getCreatedAt(),
            $token->getLastUsedAt(),
            $secret,
        );
    }
}
