<?php

declare(strict_types=1);

namespace App\Tests\Api\Mcp;

use App\Entity\OAuth\OAuthAuthorizationCode;
use App\Entity\OAuth\OAuthClient;
use App\Entity\OAuth\OAuthGrant;
use App\Entity\Platform\PlatformSettings;
use App\Repository\OAuth\OAuthGrantRepository;
use App\Tests\Api\ApiIntegrationTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Apps such as claude.ai connect to the MCP endpoint with OAuth 2.1: they
 * register, send the operator to the dashboard to allow them, and trade the
 * code for tokens.
 *
 * @internal
 *
 * @coversNothing
 */
final class McpOAuthTest extends ApiIntegrationTestCase
{
    private const string PROTOCOL_VERSION = '2025-11-25';
    private const string CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk-and-some-more';

    private string $jwt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager->createQuery('DELETE FROM '.OAuthGrant::class)->execute();
        $this->entityManager->createQuery('DELETE FROM '.OAuthAuthorizationCode::class)->execute();
        $this->entityManager->createQuery('DELETE FROM '.OAuthClient::class)->execute();
        $this->entityManager->createQuery('DELETE FROM '.PlatformSettings::class)->execute();
        $this->removeAccounts();

        $email = 'oauth-'.uniqid('', true).'@example.com';
        $this->createAccount($email, 'Str0ngPassw0rd!@#');
        $this->jwt = $this->login($email, 'Str0ngPassw0rd!@#');
    }

    public function testPublishesItsMetadataOnlyWhileTheEndpointIsOn(): void
    {
        self::assertSame(404, $this->get('/.well-known/oauth-protected-resource/v1/mcp')->getStatusCode());
        self::assertSame(404, $this->get('/.well-known/oauth-authorization-server')->getStatusCode());
        self::assertSame(404, $this->register()['status']);

        $this->switchOn();

        foreach (['/.well-known/oauth-protected-resource/v1/mcp', '/.well-known/oauth-protected-resource'] as $path) {
            $resource = self::json($this->get($path));
            self::assertSame('http://localhost/v1/mcp', $resource['resource'], $path);
            self::assertSame(['http://localhost'], $resource['authorization_servers']);
            self::assertSame(['dmarco:read', 'dmarco:write'], $resource['scopes_supported']);
        }

        $server = self::json($this->get('/.well-known/oauth-authorization-server'));
        self::assertSame('http://localhost', $server['issuer']);
        self::assertStringEndsWith('/oauth/authorize', $server['authorization_endpoint']);
        self::assertSame('http://localhost/v1/oauth/token', $server['token_endpoint']);
        self::assertSame('http://localhost/v1/oauth/register', $server['registration_endpoint']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);
        self::assertSame(['none'], $server['token_endpoint_auth_methods_supported']);
        self::assertSame(['authorization_code', 'refresh_token'], $server['grant_types_supported']);
        self::assertTrue($server['authorization_response_iss_parameter_supported']);

        // A request without a token is told where the metadata is.
        $unauthorized = $this->mcp(null);
        self::assertSame(401, $unauthorized->getStatusCode());
        self::assertSame('Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource/v1/mcp"', $unauthorized->headers->get('WWW-Authenticate'));
        self::assertStringEndsWith('error="invalid_token"', (string) $this->mcp('dmarco_oat_nonsense')->headers->get('WWW-Authenticate'));
    }

    public function testRegistersAppsAsPublicClients(): void
    {
        $this->switchOn();

        $registered = $this->register(['client_name' => "Claude\u{0007}\u{200B}", 'token_endpoint_auth_method' => 'client_secret_basic']);
        self::assertSame(201, $registered['status']);
        self::assertMatchesRegularExpression('/^[a-z0-9]{32}$/', $registered['body']['client_id']);
        self::assertSame('Claude', $registered['body']['client_name']);
        self::assertSame([self::CALLBACK], $registered['body']['redirect_uris']);
        self::assertSame('none', $registered['body']['token_endpoint_auth_method']);
        self::assertArrayNotHasKey('client_secret', $registered['body']);

        self::assertSame('Unnamed app', $this->register(['client_name' => null])['body']['client_name']);
        self::assertSame(201, $this->register(['redirect_uris' => ['http://localhost:3118/callback', 'http://127.0.0.1/callback', 'http://[::1]/callback']])['status']);

        // An international domain is taken as punycode, which is what the operator is shown.
        self::assertSame(201, $this->register(['redirect_uris' => ['https://xn--laude-0ye.ai/callback']])['status']);

        foreach ([
            [],
            ['http://claude.example/callback'],
            ['javascript:alert(1)'],
            ['ms-msdt:/id'],
            ['cursor://anysphere.cursor-retrieval/oauth/callback'],
            ['https://claude.ai/callback#x'],
            ['https://user@claude.ai/callback'],
            // A look-alike letter from another alphabet: the browser would go to xn--laude-0ye.ai.
            ["https://\u{0441}laude.ai/api/mcp/auth_callback"],
            // A browser reads the backslash as a slash and goes to evil.example.
            ['https://evil.example\\.claude.ai/callback'],
            ['https://claude.ai/call back'],
            ["https://claude.ai/callback\n"],
            [42],
            'https://claude.ai/callback',
        ] as $redirectUris) {
            $refused = $this->register(['redirect_uris' => $redirectUris]);
            self::assertSame(400, $refused['status'], json_encode($redirectUris, JSON_THROW_ON_ERROR));
            self::assertSame('invalid_redirect_uri', $refused['body']['error']);
        }

        self::assertSame('invalid_client_metadata', $this->register(['grant_types' => ['client_credentials']])['body']['error']);
        self::assertSame('invalid_client_metadata', $this->register(['response_types' => ['token']])['body']['error']);
        self::assertSame('invalid_client_metadata', self::json($this->post('/v1/oauth/register', [], 'not json'))['error']);
    }

    public function testConnectsAnAppAndUsesItsTokens(): void
    {
        $this->switchOn();
        $clientId = $this->register()['body']['client_id'];
        $query = $this->authorizationQuery($clientId, ['scope' => 'dmarco:read dmarco:write']);

        $shown = $this->api('GET', '/v1/oauth/authorization?'.http_build_query($query));
        self::assertSame(200, $shown['status'], json_encode($shown['body'], JSON_THROW_ON_ERROR));
        self::assertSame(['clientName' => 'Claude', 'redirectHost' => 'claude.ai', 'asksToWrite' => true], $shown['body']);

        // The operator may give less than the app asks for.
        $redirect = $this->decide($query, 'read');
        self::assertStringStartsWith(self::CALLBACK.'?code=', $redirect);
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $answer);
        self::assertSame('xyz', $answer['state']);
        self::assertSame('http://localhost', $answer['iss']);

        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $answer['code'], 'client_id' => $clientId, 'redirect_uri' => self::CALLBACK, 'code_verifier' => self::VERIFIER, 'resource' => 'http://localhost/v1/mcp']);
        self::assertSame(200, $tokens['status'], json_encode($tokens['body'], JSON_THROW_ON_ERROR));
        self::assertSame('no-store, private', $tokens['cacheControl']);
        self::assertSame('Bearer', $tokens['body']['token_type']);
        self::assertSame(3600, $tokens['body']['expires_in']);
        self::assertSame('dmarco:read', $tokens['body']['scope']);
        self::assertStringStartsWith('dmarco_oat_', $tokens['body']['access_token']);
        self::assertStringStartsWith('dmarco_ort_', $tokens['body']['refresh_token']);

        self::assertSame(8, \count($this->tools($tokens['body']['access_token'])));

        // An access token opens nothing but the MCP endpoint.
        self::assertSame(401, $this->requestJson('GET', '/v1/dmarc/domains', headers: ['Authorization' => 'Bearer '.$tokens['body']['access_token']])->getStatusCode());

        $connections = $this->api('GET', '/v1/platform/mcp/connections')['body'];
        self::assertCount(1, $connections);
        self::assertSame('Claude', $connections[0]['name']);
        self::assertSame('claude.ai', $connections[0]['redirectHost']);
        self::assertSame('read', $connections[0]['scope']);
        self::assertNotNull($connections[0]['lastUsedAt']);
        self::assertStringNotContainsString($tokens['body']['access_token'], json_encode($connections, JSON_THROW_ON_ERROR));

        // A code works once.
        self::assertSame('invalid_grant', $this->token(['grant_type' => 'authorization_code', 'code' => $answer['code'], 'client_id' => $clientId, 'code_verifier' => self::VERIFIER])['body']['error']);

        // A refresh replaces both tokens, and the old access token stops working.
        $refreshed = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['body']['refresh_token'], 'client_id' => $clientId]);
        self::assertSame(200, $refreshed['status']);
        self::assertNotSame($tokens['body']['refresh_token'], $refreshed['body']['refresh_token']);
        self::assertSame(401, $this->mcp($tokens['body']['access_token'])->getStatusCode());
        self::assertSame(200, $this->mcp($refreshed['body']['access_token'])->getStatusCode());

        // Disconnecting ends both tokens at once.
        self::assertSame(204, $this->api('DELETE', '/v1/platform/mcp/connections/'.$connections[0]['id'])['status']);
        self::assertSame(401, $this->mcp($refreshed['body']['access_token'])->getStatusCode());
        self::assertSame('invalid_grant', $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshed['body']['refresh_token']])['body']['error']);
        self::assertSame([], $this->api('GET', '/v1/platform/mcp/connections')['body']);
    }

    public function testAReusedRefreshTokenEndsTheConnection(): void
    {
        $this->switchOn();
        $clientId = $this->register()['body']['client_id'];
        $first = $this->connect($clientId, 'read');

        $second = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $clientId])['body'];
        self::assertSame(200, $this->mcp($second['access_token'])->getStatusCode());

        // The first refresh token comes back: someone has a copy of it.
        $reused = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token']]);
        self::assertSame(400, $reused['status']);
        self::assertSame('invalid_grant', $reused['body']['error']);

        self::assertSame(401, $this->mcp($second['access_token'])->getStatusCode());
        self::assertSame('invalid_grant', $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $second['refresh_token']])['body']['error']);
        self::assertSame([], $this->api('GET', '/v1/platform/mcp/connections')['body']);
    }

    public function testOnlyOneOfTwoRefreshesWithTheSameTokenGetsThrough(): void
    {
        $this->switchOn();
        $clientId = $this->register()['body']['client_id'];
        $first = $this->connect($clientId, 'read');
        $grants = $this->entityManager->getRepository(OAuthGrant::class);
        self::assertInstanceOf(OAuthGrantRepository::class, $grants);
        $grant = $grants->findOneByRefreshTokenHash(hash('sha256', $first['refresh_token']));
        self::assertNotNull($grant);

        // A refresh that read the connection before another one changed it.
        $second = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $clientId])['body'];
        $later = new \DateTimeImmutable('+1 hour');
        self::assertFalse($grants->rotate($grant, hash('sha256', $first['refresh_token']), str_repeat('a', 64), $later, str_repeat('b', 64), $later));

        self::assertSame(200, $this->mcp($second['access_token'])->getStatusCode());
        self::assertSame(200, $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $second['refresh_token'], 'client_id' => $clientId])['status']);
    }

    public function testAnAppGivenChangeAccessGetsTheToolsThatChangeSomething(): void
    {
        $this->switchOn();
        $clientId = $this->register()['body']['client_id'];

        $tokens = $this->connect($clientId, 'read_write');
        self::assertSame('dmarco:read dmarco:write', $tokens['scope']);
        self::assertSame(12, \count($this->tools($tokens['access_token'])));
    }

    public function testRefusesAuthorizationRequestsThatAreNotRight(): void
    {
        $this->switchOn();
        $clientId = $this->register()['body']['client_id'];

        // Errors the app cannot be told of, since it is not known to be genuine.
        foreach ([['client_id' => 'unknown'], ['redirect_uri' => 'https://evil.example/callback']] as $change) {
            $refused = $this->api('GET', '/v1/oauth/authorization?'.http_build_query([...$this->authorizationQuery($clientId), ...$change]));
            self::assertSame(400, $refused['status']);
            self::assertNull($refused['body']['redirectTo']);
        }

        // Errors the app hears of, on its own redirect URI.
        foreach ([
            'invalid_request' => ['code_challenge' => null],
            'unsupported_response_type' => ['response_type' => 'token'],
            'invalid_target' => ['resource' => 'https://elsewhere.example/v1/mcp'],
        ] as $error => $change) {
            $refused = $this->api('GET', '/v1/oauth/authorization?'.http_build_query([...$this->authorizationQuery($clientId), ...$change]));
            self::assertSame(400, $refused['status'], $error);
            self::assertSame($error, $refused['body']['error']);
            self::assertStringStartsWith(self::CALLBACK.'?error='.$error, $refused['body']['redirectTo']);
            self::assertStringContainsString('state=xyz', $refused['body']['redirectTo']);
        }
        self::assertSame('invalid_request', $this->api('GET', '/v1/oauth/authorization?'.http_build_query([...$this->authorizationQuery($clientId), 'code_challenge_method' => 'plain']))['body']['error']);

        // The resource may be written in any canonical form.
        self::assertSame(200, $this->api('GET', '/v1/oauth/authorization?'.http_build_query([...$this->authorizationQuery($clientId), 'resource' => 'HTTP://LOCALHOST:80/v1/mcp/']))['status']);

        // The operator may refuse.
        $denied = $this->decide($this->authorizationQuery($clientId), null);
        self::assertStringStartsWith(self::CALLBACK.'?error=access_denied', $denied);
        self::assertSame(0, $this->entityManager->getRepository(OAuthAuthorizationCode::class)->count([]));

        // Only a signed-in operator may decide.
        self::assertSame(401, $this->requestJson('GET', '/v1/oauth/authorization?'.http_build_query($this->authorizationQuery($clientId)))->getStatusCode());
        self::assertSame(401, $this->requestJson('POST', '/v1/oauth/authorization', ['params' => $this->authorizationQuery($clientId), 'access' => 'read_write'])->getStatusCode());
    }

    public function testLoopbackRedirectsMatchOnAnyPort(): void
    {
        $this->switchOn();
        $clientId = $this->register(['redirect_uris' => ['http://127.0.0.1/callback']])['body']['client_id'];

        self::assertSame(200, $this->api('GET', '/v1/oauth/authorization?'.http_build_query($this->authorizationQuery($clientId, ['redirect_uri' => 'http://127.0.0.1:54321/callback'])))['status']);
        self::assertSame(400, $this->api('GET', '/v1/oauth/authorization?'.http_build_query($this->authorizationQuery($clientId, ['redirect_uri' => 'http://127.0.0.1:54321/other'])))['status']);
        self::assertSame(400, $this->api('GET', '/v1/oauth/authorization?'.http_build_query($this->authorizationQuery($clientId, ['redirect_uri' => 'http://localhost:54321/callback'])))['status']);
        self::assertSame(400, $this->api('GET', '/v1/oauth/authorization?'.http_build_query($this->authorizationQuery($clientId, ['redirect_uri' => 'http://127.0.0.1:54321\\@evil.example/callback'])))['status']);
    }

    public function testTheTokenEndpointChecksEveryPartOfTheCode(): void
    {
        $this->switchOn();
        $clientId = $this->register()['body']['client_id'];
        $otherClientId = $this->register()['body']['client_id'];

        $exchange = fn (string $code, array $change = []): array => $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'code_verifier' => self::VERIFIER,
            ...$change,
        ]);

        // A wrong verifier uses the code up.
        $code = $this->code($clientId);
        self::assertSame('invalid_grant', $exchange($code, ['code_verifier' => str_repeat('a', 43)])['body']['error']);
        self::assertSame('invalid_grant', $exchange($code)['body']['error']);

        self::assertSame('invalid_grant', $exchange($this->code($clientId), ['client_id' => $otherClientId])['body']['error']);
        self::assertSame('invalid_grant', $exchange($this->code($clientId), ['redirect_uri' => 'https://claude.ai/other'])['body']['error']);
        self::assertSame('invalid_grant', $exchange($this->code($clientId), ['code_verifier' => null])['body']['error']);
        self::assertSame('invalid_target', $exchange($this->code($clientId), ['resource' => 'https://elsewhere.example/v1/mcp'])['body']['error']);

        $unknown = $exchange($this->code($clientId), ['client_id' => 'unknown']);
        self::assertSame(401, $unknown['status']);
        self::assertSame('invalid_client', $unknown['body']['error']);

        // A code lasts ten minutes.
        $code = $this->code($clientId);
        $this->entityManager->createQuery('UPDATE '.OAuthAuthorizationCode::class.' c SET c.expiresAt = :past')->setParameter('past', new \DateTimeImmutable('-1 minute'))->execute();
        $this->entityManager->clear();
        self::assertSame('invalid_grant', $exchange($code)['body']['error']);

        self::assertSame('unsupported_grant_type', $this->token(['grant_type' => 'client_credentials'])['body']['error']);
        self::assertSame('invalid_request', $this->token([])['body']['error']);

        // An access token lasts an hour.
        $tokens = $this->connect($clientId, 'read');
        $this->entityManager->createQuery('UPDATE '.OAuthGrant::class.' g SET g.accessTokenExpiresAt = :past')->setParameter('past', new \DateTimeImmutable('-1 second'))->execute();
        $this->entityManager->clear();
        self::assertSame(401, $this->mcp($tokens['access_token'])->getStatusCode());
    }

    public function testRemovesAppsThatWereNeverAllowed(): void
    {
        $this->switchOn();
        $unused = $this->register()['body']['client_id'];
        $connected = $this->register()['body']['client_id'];
        $this->connect($connected, 'read');

        $this->entityManager->createQuery('UPDATE '.OAuthClient::class.' c SET c.createdAt = :old')->setParameter('old', new \DateTimeImmutable('-2 days'))->execute();
        $this->entityManager->clear();
        $this->register();

        $repository = $this->entityManager->getRepository(OAuthClient::class);
        self::assertNull($repository->findOneBy(['clientId' => $unused]));
        self::assertNotNull($repository->findOneBy(['clientId' => $connected]));
    }

    public function testThrottlesRegistrationsAndTokens(): void
    {
        $this->switchOn();

        $rejected = function (ContainerInterface $container): void {
            $container->set('limiter.oauth_registration', $this->mockRejectedLimiterFactory());
            $container->set('limiter.mcp', $this->mockRejectedLimiterFactory());
        };

        self::assertSame(429, $this->post('/v1/oauth/register', [], '{}', $rejected)->getStatusCode());
        // The limiters stay replaced for the rest of the test.
        self::assertSame(429, $this->post('/v1/oauth/token', ['grant_type' => 'refresh_token'])->getStatusCode());
    }

    public function testRegistrationsHaveALimitInAllToo(): void
    {
        $this->switchOn();

        $response = $this->post('/v1/oauth/register', [], '{}', function (ContainerInterface $container): void {
            $container->set('limiter.oauth_registration', $this->mockAcceptedLimiterFactory());
            $container->set('limiter.oauth_registration_total', $this->mockRejectedLimiterFactory());
        });

        self::assertSame(429, $response->getStatusCode());
    }

    /**
     * Registers, allows and exchanges the code in one go.
     *
     * @return array<string, mixed>
     */
    private function connect(string $clientId, string $access): array
    {
        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $this->code($clientId, $access), 'client_id' => $clientId, 'code_verifier' => self::VERIFIER]);
        self::assertSame(200, $tokens['status'], json_encode($tokens['body'], JSON_THROW_ON_ERROR));

        return $tokens['body'];
    }

    private function code(string $clientId, string $access = 'read'): string
    {
        parse_str((string) parse_url($this->decide($this->authorizationQuery($clientId), $access), PHP_URL_QUERY), $answer);
        self::assertIsString($answer['code'] ?? null);

        return $answer['code'];
    }

    /**
     * @param array<string, string|null> $params
     */
    private function decide(array $params, ?string $access): string
    {
        $decided = $this->api('POST', '/v1/oauth/authorization', ['params' => $params, 'access' => $access]);
        self::assertSame(200, $decided['status'], json_encode($decided['body'], JSON_THROW_ON_ERROR));

        return $decided['body']['redirectTo'];
    }

    /**
     * @param array<string, string|null> $change
     *
     * @return array<string, string|null>
     */
    private function authorizationQuery(string $clientId, array $change = []): array
    {
        return [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'state' => 'xyz',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            ...$change,
        ];
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array{body: mixed, status: int}
     */
    private function register(array $change = []): array
    {
        $metadata = array_filter([
            'client_name' => 'Claude',
            'redirect_uris' => [self::CALLBACK],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            ...$change,
        ], static fn (mixed $value): bool => null !== $value);
        $response = $this->post('/v1/oauth/register', [], json_encode($metadata, JSON_THROW_ON_ERROR));

        return ['body' => self::json($response), 'status' => $response->getStatusCode()];
    }

    /**
     * @param array<string, string|null> $form
     *
     * @return array{body: mixed, status: int, cacheControl: string|null}
     */
    private function token(array $form): array
    {
        $response = $this->post('/v1/oauth/token', array_filter($form, static fn (?string $value): bool => null !== $value));

        return ['body' => self::json($response), 'status' => $response->getStatusCode(), 'cacheControl' => $response->headers->get('Cache-Control')];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tools(string $accessToken): array
    {
        $initialized = $this->mcp($accessToken);
        self::assertSame(200, $initialized->getStatusCode(), (string) $initialized->getContent());
        $session = (string) $initialized->headers->get('Mcp-Session-Id');
        self::assertSame(202, $this->mcp($accessToken, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $session)->getStatusCode());

        $listed = $this->mcp($accessToken, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $session);
        self::assertSame(200, $listed->getStatusCode());

        return self::json($listed)['result']['tools'];
    }

    /**
     * Sends initialize, unless another message is given.
     *
     * @param array<string, mixed>|null $message
     */
    private function mcp(?string $accessToken, ?array $message = null, ?string $sessionId = null): Response
    {
        $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => self::PROTOCOL_VERSION];
        if (null !== $accessToken) {
            $headers['Authorization'] = 'Bearer '.$accessToken;
        }
        if (null !== $sessionId) {
            $headers['Mcp-Session-Id'] = $sessionId;
        }

        return $this->requestJson('POST', '/v1/mcp', $message ?? [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => self::PROTOCOL_VERSION, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1.0']],
        ], $headers);
    }

    private function get(string $uri): Response
    {
        return $this->requestJson('GET', $uri);
    }

    /**
     * A form post, or a raw body when $content is given, as OAuth clients send them.
     *
     * @param array<string, string> $form
     */
    private function post(string $uri, array $form, ?string $content = null, ?callable $configureContainer = null): Response
    {
        if (!self::$booted) {
            self::bootKernel();
        }
        if (null !== $configureContainer) {
            $configureContainer(self::getContainer());
        }

        $request = Request::create($uri, 'POST', $form, content: $content);
        if (null !== $content) {
            $request->headers->set('Content-Type', 'application/json');
        }

        return self::$kernel->handle($request);
    }

    private function switchOn(): void
    {
        self::assertSame(200, $this->api('PATCH', '/v1/platform/settings', ['mcpEnabled' => true])['status']);
    }

    /**
     * @param array<string, mixed>|null $payload
     *
     * @return array{body: mixed, status: int}
     */
    private function api(string $method, string $uri, ?array $payload = null): array
    {
        $response = $this->requestJson(method: $method, uri: $uri, payload: $payload, headers: $this->authorizeHeaders($this->jwt));
        $content = (string) $response->getContent();

        return [
            'body' => '' === $content ? null : json_decode($content, true, 512, JSON_THROW_ON_ERROR),
            'status' => $response->getStatusCode(),
        ];
    }

    private static function json(Response $response): mixed
    {
        $content = (string) $response->getContent();
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/event-stream')) {
            preg_match('/^data: (.+)$/m', $content, $matches);
            $content = $matches[1] ?? '';
        }

        return '' === $content ? null : json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }
}
