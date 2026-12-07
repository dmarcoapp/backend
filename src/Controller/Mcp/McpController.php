<?php

declare(strict_types=1);

namespace App\Controller\Mcp;

use App\Service\Mcp\McpAuthenticator;
use App\Service\Mcp\McpServerFactory;
use App\Service\OAuth\OAuthUrls;
use App\Service\Platform\PlatformSettingsProvider;
use Mcp\Server\Transport\Http\Middleware\PassthroughMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PsrHttpMessage\HttpFoundationFactoryInterface;
use Symfony\Bridge\PsrHttpMessage\HttpMessageFactoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The Model Context Protocol endpoint, over Streamable HTTP, for AI
 * assistants. It sits outside the signed-in API, in a firewall of its own,
 * so an MCP token, or an access token of an app connected with OAuth, is all
 * that lets a request in, and neither opens anything else.
 */
final class McpController extends AbstractController
{
    public function __construct(
        private readonly PlatformSettingsProvider $settings,
        private readonly McpAuthenticator $authenticator,
        private readonly OAuthUrls $urls,
        private readonly McpServerFactory $serverFactory,
        private readonly RateLimiterFactoryInterface $mcpLimiter,
        private readonly HttpMessageFactoryInterface $psrRequests,
        private readonly HttpFoundationFactoryInterface $symfonyResponses,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly LoggerInterface $logger,
    ) {}

    #[OA\Post(summary: 'The MCP endpoint (Streamable HTTP). Authorization: Bearer <MCP token or OAuth access token>.')]
    #[OA\Response(response: 200, description: 'A JSON-RPC answer.')]
    #[OA\Response(response: 401, description: 'No valid token. WWW-Authenticate points to the OAuth metadata.')]
    #[OA\Response(response: 404, description: 'The MCP endpoint is off.')]
    #[OA\Response(response: 429, description: 'Too many requests from this address.')]
    #[OA\Tag(name: 'MCP')]
    #[Route('/v1/mcp', name: 'app_mcp', methods: [Request::METHOD_GET, Request::METHOD_POST, Request::METHOD_DELETE])]
    public function handle(Request $request): Response
    {
        if (!$this->settings->isMcpEnabled()) {
            throw new NotFoundHttpException('The MCP endpoint is off.');
        }

        // Counted before the token is checked, so guessing tokens is throttled too.
        $limit = $this->mcpLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }

        $authorization = $request->headers->get('Authorization');
        $caller = $this->authenticator->authenticate($authorization);
        if (null === $caller) {
            // Points OAuth clients to where they learn how to sign in (RFC 9728).
            $challenge = sprintf('Bearer resource_metadata="%s"', $this->urls->resourceMetadata());
            if (null !== $authorization) {
                $challenge .= ', error="invalid_token"';
            }

            return new JsonResponse(['error' => 'A valid MCP token or OAuth access token is required.'], Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => $challenge]);
        }

        // The SDK's default middleware guards local servers that have no
        // sign-in against DNS rebinding. Here every request brings a token,
        // and Caddy only answers for the installation's own domain.
        $transport = new StreamableHttpTransport(
            $this->psrRequests->createRequest($request),
            $this->responseFactory,
            $this->streamFactory,
            $this->logger,
            [new PassthroughMiddleware()],
        );

        $response = $this->serverFactory->create($caller)->run($transport);
        assert($response instanceof ResponseInterface);

        return $this->symfonyResponses->createResponse($response);
    }
}
