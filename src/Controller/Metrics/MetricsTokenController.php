<?php

declare(strict_types=1);

namespace App\Controller\Metrics;

use App\Entity\User\User;
use App\Service\Metrics\MetricsToken;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(User::ROLE)]
final class MetricsTokenController extends AbstractController
{
    public function __construct(
        private readonly MetricsToken $token,
    ) {}

    #[OA\Post(
        summary: 'Makes a new metrics token, which replaces the one before. The token is in this response only.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(
        response: 201,
        description: 'The new token.',
        content: new OA\JsonContent(properties: [new OA\Property(property: 'token', type: 'string')], type: 'object'),
    )]
    #[OA\Tag(name: 'Metrics')]
    #[Route('/v1/platform/metrics-token', name: 'app_metrics_token_create', methods: [Request::METHOD_POST])]
    public function create(): JsonResponse
    {
        return new JsonResponse(['token' => $this->token->create()], Response::HTTP_CREATED);
    }

    #[OA\Delete(
        summary: 'Deletes the metrics token, so that nothing can scrape the metrics until a new one is made.',
        security: [['Bearer' => []]],
    )]
    #[OA\Response(response: 204, description: 'The token is gone.')]
    #[OA\Tag(name: 'Metrics')]
    #[Route('/v1/platform/metrics-token', name: 'app_metrics_token_delete', methods: [Request::METHOD_DELETE])]
    public function delete(): Response
    {
        $this->token->revoke();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
