<?php

declare(strict_types=1);

namespace App\Controller\Mcp;

use App\DTO\Output\Mcp\McpConnectionApi;
use App\Entity\OAuth\OAuthGrant;
use App\Entity\User\User;
use App\Repository\OAuth\OAuthGrantRepository;
use App\Service\OAuth\OAuthClients;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The apps the operator connected to the MCP endpoint with OAuth.
 */
#[IsGranted(User::ROLE)]
final class McpConnectionController extends AbstractController
{
    public function __construct(
        private readonly OAuthGrantRepository $grants,
    ) {}

    #[OA\Get(summary: 'Lists the apps connected with OAuth.', security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'The connected apps.', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: new Model(type: McpConnectionApi::class))))]
    #[OA\Tag(name: 'MCP')]
    #[Route('/v1/platform/mcp/connections', name: 'app_mcp_connection_list', methods: [Request::METHOD_GET])]
    public function list(): JsonResponse
    {
        return new JsonResponse(array_map(
            static fn (OAuthGrant $grant): McpConnectionApi => new McpConnectionApi(
                (string) $grant->getId()?->toRfc4122(),
                $grant->getClient()->getName(),
                OAuthClients::displayHost($grant->getClient()->getRedirectUris()[0] ?? ''),
                $grant->getScope(),
                $grant->getCreatedAt(),
                $grant->getLastUsedAt(),
            ),
            $this->grants->findActive(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        ));
    }

    #[OA\Delete(summary: 'Disconnects an app. Its tokens stop working at once.', security: [['Bearer' => []]])]
    #[OA\Response(response: 204, description: 'Disconnected.')]
    #[OA\Tag(name: 'MCP')]
    #[Route('/v1/platform/mcp/connections/{grant}', name: 'app_mcp_connection_delete', methods: [Request::METHOD_DELETE])]
    public function delete(OAuthGrant $grant): Response
    {
        $this->grants->delete($grant);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
