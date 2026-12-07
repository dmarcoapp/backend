<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Platform\PlatformSettings;
use App\Service\Release\ReleaseChecker;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @internal
 *
 * @coversNothing
 */
final class VersionTest extends ApiIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager->createQuery('DELETE FROM '.PlatformSettings::class)->execute();
        $this->entityManager->clear();
        self::getContainer()->get(CacheInterface::class)->delete(ReleaseChecker::CACHE_KEY);
    }

    public function testNeedsASignIn(): void
    {
        self::assertSame(401, $this->requestJson(method: 'GET', uri: '/v1/platform/version')->getStatusCode());
    }

    public function testShowsTheVersionAndTheLatestReleases(): void
    {
        $token = $this->signIn('version-latest@example.com');
        self::ensureKernelShutdown();

        $client = new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse(json_encode([
            'tag_name' => str_contains($url, '/backend/') ? 'v0.11' : 'v0.11.2',
        ], JSON_THROW_ON_ERROR)));

        $response = $this->requestJson(
            method: 'GET',
            uri: '/v1/platform/version',
            headers: $this->authorizeHeaders($token),
            configureContainer: static function ($container) use ($client): void {
                $container->set(HttpClientInterface::class, $client);
            },
            catch: false,
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('dev', $payload['version']);
        self::assertTrue($payload['updateCheckEnabled']);
        self::assertSame('0.11', $payload['latestBackend']);
        self::assertSame('0.11.2', $payload['latestDashboard']);
        self::assertNotNull($payload['checkedAt']);
    }

    public function testSaysNothingAboutReleasesWhileTheCheckIsOff(): void
    {
        $token = $this->signIn('version-off@example.com');

        $response = $this->requestJson(
            method: 'PATCH',
            uri: '/v1/platform/settings',
            payload: ['updateCheckEnabled' => false],
            headers: $this->authorizeHeaders($token),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($payload['updateCheckEnabled']);
        self::ensureKernelShutdown();

        $client = new MockHttpClient(static fn (): MockResponse => self::fail('GitHub was asked.'));

        $response = $this->requestJson(
            method: 'GET',
            uri: '/v1/platform/version',
            headers: $this->authorizeHeaders($token),
            configureContainer: static function ($container) use ($client): void {
                $container->set(HttpClientInterface::class, $client);
            },
        );

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($payload['updateCheckEnabled']);
        self::assertNull($payload['latestBackend']);
        self::assertNull($payload['latestDashboard']);
        self::assertNull($payload['checkedAt']);
    }

    private function signIn(string $email): string
    {
        $this->createAccount($email, 'Str0ngPassw0rd!@#');

        return $this->login($email, 'Str0ngPassw0rd!@#');
    }
}
