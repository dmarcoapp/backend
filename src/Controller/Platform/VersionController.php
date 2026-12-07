<?php

declare(strict_types=1);

namespace App\Controller\Platform;

use App\DTO\Output\Platform\VersionApi;
use App\Entity\User\User;
use App\Service\Release\ReleaseChecker;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(User::ROLE)]
final class VersionController extends AbstractController
{
    public function __construct(
        private readonly ReleaseChecker $releaseChecker,
    ) {}

    #[OA\Get(
        summary: 'Gets the running backend version and, while the update check is on, the latest releases on GitHub.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(
        response: 200,
        description: 'The running version and the latest releases.',
        content: new Model(type: VersionApi::class)
    )]
    #[OA\Tag(name: 'Platform')]
    #[Route('/v1/platform/version', name: 'app_platform_version_get', methods: [Request::METHOD_GET])]
    public function get(): JsonResponse
    {
        $latest = $this->releaseChecker->latest();

        return new JsonResponse(new VersionApi(
            version: $this->releaseChecker->currentVersion(),
            updateCheckEnabled: null !== $latest,
            latestBackend: $latest['backend'] ?? null,
            latestDashboard: $latest['dashboard'] ?? null,
            checkedAt: $latest['checkedAt'] ?? null,
        ));
    }
}
