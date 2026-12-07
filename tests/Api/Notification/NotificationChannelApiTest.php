<?php

declare(strict_types=1);

namespace App\Tests\Api\Notification;

use App\Entity\Notification\NotificationChannel;
use App\Repository\Notification\NotificationChannelRepository;
use App\Service\Notification\ChannelConfigs;
use App\Tests\Api\ApiIntegrationTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @internal
 *
 * @coversNothing
 */
final class NotificationChannelApiTest extends ApiIntegrationTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager->createQuery('DELETE FROM '.NotificationChannel::class)->execute();
        $this->removeAccounts();
        $this->createAccount('channels@example.com', 'Str0ngPassw0rd!@#');
        $this->token = $this->login('channels@example.com', 'Str0ngPassw0rd!@#');
    }

    public function testAddsAnNtfyChannelAndNeverShowsItsToken(): void
    {
        $created = $this->call('POST', '/v1/platform/notifications/channels', [
            'config' => ['serverUrl' => 'https://ntfy.example.com/', 'token' => 'tk_secret-token', 'topic' => 'dmarc-alerts'],
            'name' => 'Phone',
            'type' => 'ntfy',
        ]);

        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('tk_secret', json_encode($created['body'], JSON_THROW_ON_ERROR));
        self::assertSame([
            'hasPassword' => false,
            'hasToken' => true,
            'serverUrl' => 'https://ntfy.example.com',
            'topic' => 'dmarc-alerts',
            'username' => null,
        ], $created['body']['config']);
        // A new channel takes the alerts, not the weekly summary.
        self::assertSame(['domain_inactive', 'mailbox_failing', 'mailbox_recovered'], $created['body']['events']);

        $this->entityManager->clear();
        $channel = self::getContainer()->get(NotificationChannelRepository::class)->find($created['body']['id']);
        self::assertInstanceOf(NotificationChannel::class, $channel);
        self::assertStringNotContainsString('tk_secret', $channel->getEncryptedConfig());
        self::assertSame('tk_secret-token', self::getContainer()->get(ChannelConfigs::class)->read($channel)['token']);
    }

    public function testChangesKeepTheSettingsLeftOut(): void
    {
        $id = $this->createDiscord();

        $updated = $this->call('PATCH', '/v1/platform/notifications/channels/'.$id, [
            'enabled' => false,
            'events' => ['weekly_overview'],
            'name' => 'Ops chat',
        ]);

        self::assertSame(200, $updated['status'], json_encode($updated['body'], JSON_THROW_ON_ERROR));
        self::assertSame('Ops chat', $updated['body']['name']);
        self::assertFalse($updated['body']['enabled']);
        self::assertSame(['weekly_overview'], $updated['body']['events']);
        self::assertSame('https://discord.com/api/webhooks/123456/••••', $updated['body']['config']['webhookUrl']);
    }

    public function testAccountSecurityEventsCannotBeRoutedToAChannel(): void
    {
        $id = $this->createDiscord();

        $refused = $this->call('PATCH', '/v1/platform/notifications/channels/'.$id, ['events' => ['password_changed']]);
        self::assertSame(422, $refused['status']);

        $events = $this->call('GET', '/v1/platform/notifications/events')['body'];
        $routable = array_column(array_filter($events, static fn (array $event): bool => $event['routable']), 'event');
        self::assertSame(['weekly_overview', 'mailbox_failing', 'mailbox_recovered', 'domain_inactive'], $routable);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidChannels(): iterable
    {
        yield 'ntfy without a topic' => [['config' => [], 'name' => 'x', 'type' => 'ntfy'], 'topic'];
        yield 'ntfy with both kinds of sign-in' => [['config' => ['password' => 'p', 'token' => 't', 'topic' => 'a', 'username' => 'u'], 'name' => 'x', 'type' => 'ntfy'], 'not both'];
        yield 'ntfy on another scheme' => [['config' => ['serverUrl' => 'file:///etc/passwd', 'topic' => 'a'], 'name' => 'x', 'type' => 'ntfy'], 'http'];
        yield 'discord elsewhere' => [['config' => ['webhookUrl' => 'https://evil.example/api/webhooks/1/abc'], 'name' => 'x', 'type' => 'discord'], 'discord.com'];
        yield 'discord over http' => [['config' => ['webhookUrl' => 'http://discord.com/api/webhooks/1/abc'], 'name' => 'x', 'type' => 'discord'], 'discord.com'];
        yield 'webhook with a password in it' => [['config' => ['url' => 'https://user:pass@hooks.example/x'], 'name' => 'x', 'type' => 'webhook'], 'password'];
        yield 'email not an address' => [['config' => ['address' => 'nope'], 'name' => 'x', 'type' => 'email'], 'email'];
        yield 'unknown setting' => [['config' => ['color' => 'red', 'webhookUrl' => 'https://discord.com/api/webhooks/1/abc'], 'name' => 'x', 'type' => 'discord'], 'no setting'];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidChannels')]
    public function testRefusesWrongSettings(array $payload, string $message): void
    {
        $response = $this->call('POST', '/v1/platform/notifications/channels', $payload);

        self::assertSame(422, $response['status'], json_encode($response['body'], JSON_THROW_ON_ERROR));
        self::assertStringContainsStringIgnoringCase($message, json_encode($response['body'], JSON_THROW_ON_ERROR));
    }

    public function testSendsATestAndSaysWhatTheServiceAnswered(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = ['body' => $options['body'], 'url' => $url];

            return 1 === count($requests)
                ? new MockResponse('', ['http_code' => 204])
                : new MockResponse('{"message": "Unknown Webhook", "code": 10015}', ['http_code' => 404]);
        });

        $id = $this->createDiscord();
        self::ensureKernelShutdown();

        $ok = $this->call('POST', '/v1/platform/notifications/channels/'.$id.'/test', configureContainer: static function ($container) use ($client): void {
            $container->set(HttpClientInterface::class, $client);
        });
        self::assertSame(['ok' => true, 'error' => null], $ok['body']);
        self::assertSame('https://discord.com/api/webhooks/123456/abcDEF_ghi', $requests[0]['url']);
        self::assertStringContainsString('DMARCo can reach this channel', $requests[0]['body']);

        $failed = $this->call('POST', '/v1/platform/notifications/channels/'.$id.'/test');
        self::assertSame(['ok' => false, 'error' => 'Discord answered 404: Unknown Webhook'], $failed['body']);
    }

    public function testRemovesAChannel(): void
    {
        $id = $this->createDiscord();

        self::assertSame(204, $this->call('DELETE', '/v1/platform/notifications/channels/'.$id)['status']);
        self::assertSame([], $this->call('GET', '/v1/platform/notifications/channels')['body']);
    }

    private function createDiscord(): string
    {
        $created = $this->call('POST', '/v1/platform/notifications/channels', [
            'config' => ['webhookUrl' => 'https://discord.com/api/webhooks/123456/abcDEF_ghi'],
            'name' => 'Discord',
            'type' => 'discord',
        ]);
        self::assertSame(201, $created['status'], json_encode($created['body'], JSON_THROW_ON_ERROR));

        return $created['body']['id'];
    }

    /**
     * @return array{body: mixed, status: int}
     */
    private function call(string $method, string $uri, ?array $payload = null, ?callable $configureContainer = null): array
    {
        $response = $this->requestJson(method: $method, uri: $uri, payload: $payload, headers: $this->authorizeHeaders($this->token), configureContainer: $configureContainer);
        $content = (string) $response->getContent();

        return [
            'body' => '' === $content ? null : json_decode($content, true, 512, JSON_THROW_ON_ERROR),
            'status' => $response->getStatusCode(),
        ];
    }
}
