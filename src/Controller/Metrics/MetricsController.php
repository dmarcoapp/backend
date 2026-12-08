<?php

declare(strict_types=1);

namespace App\Controller\Metrics;

use App\Service\Metrics\MetricsCollector;
use App\Service\Metrics\MetricsToken;
use App\Service\Metrics\MetricsWriter;
use App\Service\Platform\PlatformSettingsProvider;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The page Prometheus scrapes. It sits outside the signed-in API, in a
 * firewall of its own, so the metrics token is all that lets a request in.
 */
final class MetricsController extends AbstractController
{
    public function __construct(
        private readonly PlatformSettingsProvider $settings,
        private readonly MetricsToken $token,
        private readonly MetricsCollector $collector,
    ) {}

    #[OA\Get(
        summary: 'Gets the metrics in the Prometheus text format. Authorization: Bearer <metrics token>.',
    )]
    #[OA\Response(response: 200, description: 'The metrics.')]
    #[OA\Response(response: 401, description: 'No valid metrics token.')]
    #[OA\Response(response: 404, description: 'The metrics endpoint is off.')]
    #[OA\Tag(name: 'Metrics')]
    #[Route('/v1/metrics', name: 'app_metrics', methods: [Request::METHOD_GET])]
    public function metrics(Request $request): Response
    {
        if (!$this->settings->isMetricsEnabled()) {
            throw new NotFoundHttpException('The metrics endpoint is off.');
        }

        if (!$this->token->isValid($request->headers->get('Authorization'))) {
            return new JsonResponse(['error' => 'A valid metrics token is required.'], Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer']);
        }

        return new Response(
            $this->collector->collect(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
            Response::HTTP_OK,
            ['Cache-Control' => 'no-store', 'Content-Type' => MetricsWriter::CONTENT_TYPE],
        );
    }
}
