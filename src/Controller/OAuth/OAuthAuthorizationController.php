<?php

declare(strict_types=1);

namespace App\Controller\OAuth;

use App\DTO\Input\OAuth\OAuthDecisionInput;
use App\DTO\Output\OAuth\OAuthAuthorizationApi;
use App\DTO\Output\OAuth\OAuthRedirectApi;
use App\Entity\User\User;
use App\Service\OAuth\OAuthAuthorizations;
use App\Service\OAuth\OAuthClients;
use App\Service\OAuth\OAuthException;
use App\Service\Platform\PlatformSettingsProvider;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The dashboard's half of the OAuth authorization endpoint. The page that
 * apps send the operator to is on the dashboard, so the operator is signed
 * in, with two-factor authentication if it is on, before allowing anything.
 */
#[IsGranted(User::ROLE)]
final class OAuthAuthorizationController extends AbstractController
{
    public function __construct(
        private readonly PlatformSettingsProvider $settings,
        private readonly OAuthAuthorizations $authorizations,
    ) {}

    #[OA\Get(summary: 'Checks an OAuth authorization request (its query, passed on as it came) and tells what the app is.', security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'The app asking to connect.', content: new Model(type: OAuthAuthorizationApi::class))]
    #[OA\Response(response: 400, description: 'An OAuth error, with redirectTo when the app should hear of it.')]
    #[OA\Response(response: 404, description: 'The MCP endpoint is off.')]
    #[OA\Tag(name: 'MCP')]
    #[Route('/v1/oauth/authorization', name: 'app_oauth_authorization_show', methods: [Request::METHOD_GET])]
    public function show(Request $request): JsonResponse
    {
        $this->assertEnabled();

        try {
            $authorization = $this->authorizations->validate($request->query->all());
        } catch (OAuthException $exception) {
            return self::error($exception);
        }

        return new JsonResponse(new OAuthAuthorizationApi(
            $authorization->client->getName(),
            OAuthClients::displayHost($authorization->redirectUri),
            $authorization->asksToWrite,
        ));
    }

    #[OA\Post(summary: 'Allows the app with the access chosen, or refuses it when access is null, and tells where to send the browser back.', security: [['Bearer' => []]])]
    #[OA\Response(response: 200, description: 'Where the browser goes.', content: new Model(type: OAuthRedirectApi::class))]
    #[OA\Response(response: 400, description: 'An OAuth error, with redirectTo when the app should hear of it.')]
    #[OA\Response(response: 404, description: 'The MCP endpoint is off.')]
    #[OA\Tag(name: 'MCP')]
    #[Route('/v1/oauth/authorization', name: 'app_oauth_authorization_decide', methods: [Request::METHOD_POST])]
    public function decide(
        #[MapRequestPayload]
        OAuthDecisionInput $input,
    ): JsonResponse {
        $this->assertEnabled();

        try {
            $authorization = $this->authorizations->validate($input->params);
        } catch (OAuthException $exception) {
            return self::error($exception);
        }

        return new JsonResponse(new OAuthRedirectApi(null === $input->access
            ? $this->authorizations->deny($authorization)
            : $this->authorizations->approve($authorization, $input->access)));
    }

    private function assertEnabled(): void
    {
        if (!$this->settings->isMcpEnabled()) {
            throw new NotFoundHttpException('The MCP endpoint is off.');
        }
    }

    private static function error(OAuthException $exception): JsonResponse
    {
        return new JsonResponse([...$exception->toArray(), 'redirectTo' => $exception->redirectTo], Response::HTTP_BAD_REQUEST);
    }
}
