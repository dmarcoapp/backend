<?php

declare(strict_types=1);

namespace App\Tests\Service\Release;

use App\Entity\Platform\PlatformSettings;
use App\Service\Release\ReleaseChecker;
use App\Tests\Support\PlatformSettingsTestFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[CoversClass(ReleaseChecker::class)]
final class ReleaseCheckerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function versionProvider(): iterable
    {
        yield 'release tag' => ['v0.10', '0.10'];
        yield 'patch release' => ['0.10.1', '0.10.1'];
        yield 'development' => ['dev', 'dev'];
        yield 'empty' => ['', 'dev'];
        yield 'branch name' => ['main', 'dev'];
        yield 'pre-release suffix' => ['v1.0-rc1', 'dev'];
    }

    #[DataProvider('versionProvider')]
    public function testReportsTheRunningVersion(string $environment, string $expected): void
    {
        self::assertSame($expected, $this->checker(new MockHttpClient(), version: $environment)->currentVersion());
    }

    public function testAsksGitHubForBothComponentsOnceADay(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = $url;
            self::assertContains('User-Agent: DMARCo', $options['headers']);

            return new MockResponse(json_encode([
                'tag_name' => str_contains($url, '/backend/') ? 'v0.10.1' : 'v0.10',
            ], JSON_THROW_ON_ERROR));
        });
        $checker = $this->checker($client);

        $latest = $checker->latest();
        $checker->latest();

        self::assertNotNull($latest);
        self::assertSame('0.10.1', $latest['backend']);
        self::assertSame('0.10', $latest['dashboard']);
        self::assertSame([
            'https://api.github.com/repos/dmarcoapp/backend/releases/latest',
            'https://api.github.com/repos/dmarcoapp/dashboard/releases/latest',
        ], $requests);
    }

    public function testAsksNothingWhileSwitchedOff(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => self::fail('GitHub was asked.'));

        $checker = $this->checker($client, new PlatformSettings('reporttoken')->setUpdateCheckEnabled(false));

        self::assertNull($checker->latest());
    }

    public function testLeavesOutWhatGitHubDidNotAnswer(): void
    {
        $client = new MockHttpClient([
            new MockResponse('{"message": "API rate limit exceeded"}', ['http_code' => 403]),
            new MockResponse('', ['error' => 'Could not resolve host']),
        ]);

        $latest = $this->checker($client)->latest();

        self::assertNotNull($latest);
        self::assertNull($latest['backend']);
        self::assertNull($latest['dashboard']);
    }

    public function testIgnoresATagThatIsNoVersion(): void
    {
        $client = new MockHttpClient([
            new MockResponse('{"tag_name": "<script>"}'),
            new MockResponse('{"name": "no tag"}'),
        ]);

        $latest = $this->checker($client)->latest();

        self::assertNotNull($latest);
        self::assertNull($latest['backend']);
        self::assertNull($latest['dashboard']);
    }

    public function testOffersOnlyANewerRelease(): void
    {
        self::assertSame('0.11', PlatformSettingsTestFactory::releaseChecker('0.11', '0.10')->availableUpdate());
        self::assertSame('0.10.1', PlatformSettingsTestFactory::releaseChecker('0.10.1', '0.10')->availableUpdate());
        self::assertNull(PlatformSettingsTestFactory::releaseChecker('0.10.0', '0.10')->availableUpdate());
        self::assertNull(PlatformSettingsTestFactory::releaseChecker('0.9', '0.10')->availableUpdate());
        self::assertNull(PlatformSettingsTestFactory::releaseChecker('0.11', 'dev')->availableUpdate());
        // The update check is off.
        self::assertNull(PlatformSettingsTestFactory::releaseChecker(null, '0.10')->availableUpdate());
    }

    public function testAnUnreachableGitHubIsNoError(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            throw new TransportException('timeout');
        });

        $latest = $this->checker($client)->latest();

        self::assertNotNull($latest);
        self::assertNull($latest['backend']);
    }

    private function checker(MockHttpClient $client, ?PlatformSettings $settings = null, string $version = 'v0.10'): ReleaseChecker
    {
        return new ReleaseChecker(
            $client,
            new ArrayAdapter(),
            PlatformSettingsTestFactory::provider($settings),
            new NullLogger(),
            $version,
        );
    }
}
