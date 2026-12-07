<?php

declare(strict_types=1);

namespace App\Tests\Service\Notification;

use App\Entity\Notification\Notification;
use App\Enum\Notification\NotificationEvent;
use App\Enum\Notification\NotificationSeverity;
use App\Service\Notification\ChannelDeliveryException;
use App\Service\Notification\NotificationLinks;
use App\Service\Notification\Sender\DiscordSender;
use App\Service\Notification\Sender\HttpDelivery;
use App\Service\Notification\Sender\NtfySender;
use App\Service\Notification\Sender\WebhookSender;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[CoversClass(NtfySender::class)]
#[CoversClass(DiscordSender::class)]
#[CoversClass(WebhookSender::class)]
#[CoversClass(HttpDelivery::class)]
final class SendersTest extends TestCase
{
    /**
     * @var list<array{url: string, headers: array<string, string>, body: string}>
     */
    private array $requests = [];

    public function testNtfyPublishesJsonToTheServerRootWithTheToken(): void
    {
        new NtfySender($this->http(new MockResponse('{}')), $this->links())->send(
            ['serverUrl' => 'https://ntfy.example.com', 'token' => 'tk_abc', 'topic' => 'alerts'],
            $this->notification(NotificationSeverity::WARNING),
        );

        self::assertSame('https://ntfy.example.com/', $this->requests[0]['url']);
        self::assertSame('Bearer tk_abc', $this->requests[0]['headers']['authorization']);
        $payload = json_decode($this->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('alerts', $payload['topic']);
        self::assertSame(4, $payload['priority']);
        self::assertSame(['warning'], $payload['tags']);
        self::assertSame('https://dmarc.example.test/domains/example.com', $payload['click']);
        self::assertSame("Three checks found nothing.\n\nDomain: example.com", $payload['message']);
    }

    public function testNtfySignsInWithAUsernameAndPassword(): void
    {
        new NtfySender($this->http(new MockResponse('{}')), $this->links())->send(
            ['password' => 'secret', 'topic' => 'alerts', 'username' => 'dmarco'],
            $this->notification(NotificationSeverity::INFO),
        );

        self::assertSame('https://ntfy.sh/', $this->requests[0]['url']);
        self::assertSame('Basic '.base64_encode('dmarco:secret'), $this->requests[0]['headers']['authorization']);
    }

    public function testDiscordPostsOneEmbedThatPingsNobody(): void
    {
        new DiscordSender($this->http(new MockResponse('', ['http_code' => 204])), $this->links())->send(
            ['webhookUrl' => 'https://discord.com/api/webhooks/1/abc'],
            $this->notification(NotificationSeverity::CRITICAL),
        );

        $payload = json_decode($this->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['parse' => []], $payload['allowed_mentions']);
        self::assertSame(0xDC2626, $payload['embeds'][0]['color']);
        self::assertSame('example.com is gone from DNS', $payload['embeds'][0]['title']);
        self::assertSame([['inline' => true, 'name' => 'Domain', 'value' => 'example.com']], $payload['embeds'][0]['fields']);
    }

    public function testWebhookSignsTheTimestampAndTheBody(): void
    {
        new WebhookSender($this->http(new MockResponse('ok')), $this->links())->send(
            ['secret' => 's3cret', 'url' => 'https://hooks.example/dmarco'],
            $notification = $this->notification(NotificationSeverity::INFO),
        );

        $request = $this->requests[0];
        $timestamp = $request['headers']['x-dmarco-timestamp'];
        self::assertSame('sha256='.hash_hmac('sha256', $timestamp.'.'.$request['body'], 's3cret'), $request['headers']['x-dmarco-signature']);
        self::assertSame('domain_inactive', $request['headers']['x-dmarco-event']);
        self::assertSame($notification->getId()->toRfc4122(), $request['headers']['x-dmarco-delivery']);

        $payload = json_decode($request['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(WebhookSender::PAYLOAD_VERSION, $payload['version']);
        self::assertSame('domain_inactive', $payload['event']);
    }

    public function testAWebhookTestSaysItIsATest(): void
    {
        new WebhookSender($this->http(new MockResponse('ok')), $this->links())->send(
            ['url' => 'https://hooks.example/dmarco'],
            $this->notification(NotificationSeverity::INFO)->markTest(),
        );

        self::assertSame('test', $this->requests[0]['headers']['x-dmarco-event']);
        self::assertSame('test', json_decode($this->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR)['event']);
    }

    public function testAWebhookWithoutASecretIsNotSigned(): void
    {
        new WebhookSender($this->http(new MockResponse('ok')), $this->links())->send(['url' => 'https://hooks.example/dmarco'], $this->notification(NotificationSeverity::INFO));

        self::assertArrayNotHasKey('x-dmarco-signature', $this->requests[0]['headers']);
    }

    public function testTooManyRequestsCanBeRetriedAfterTheTimeAsked(): void
    {
        $exception = $this->failure(new MockResponse('{"message": "You are being rate limited.", "retry_after": 2.5}', ['http_code' => 429]));

        self::assertTrue($exception->retryable);
        self::assertSame(3, $exception->retryAfter);
        self::assertSame('Discord answered 429: You are being rate limited.', $exception->getMessage());
    }

    public function testARefusalIsNotRetried(): void
    {
        $exception = $this->failure(new MockResponse('{"error": "unauthorized"}', ['http_code' => 401]));

        self::assertFalse($exception->retryable);
        self::assertSame('Discord answered 401: unauthorized', $exception->getMessage());
    }

    public function testAServerOutOfReachIsRetried(): void
    {
        $exception = $this->failure(new MockResponse('', ['error' => 'Connection refused']));

        self::assertTrue($exception->retryable);
        self::assertStringStartsWith('Discord could not be reached', $exception->getMessage());
    }

    private function failure(MockResponse $response): ChannelDeliveryException
    {
        try {
            new DiscordSender($this->http($response), $this->links())->send(['webhookUrl' => 'https://discord.com/api/webhooks/1/abc'], $this->notification(NotificationSeverity::INFO));
        } catch (ChannelDeliveryException $e) {
            return $e;
        }

        self::fail('The delivery did not fail.');
    }

    private function http(MockResponse $response): HttpDelivery
    {
        return new HttpDelivery(new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $headers = [];
            foreach ($options['headers'] as $line) {
                [$name, $value] = explode(': ', $line, 2);
                $headers[strtolower($name)] = $value;
            }
            $this->requests[] = ['body' => (string) $options['body'], 'headers' => $headers, 'url' => $url];

            return $response;
        }));
    }

    private function links(): NotificationLinks
    {
        return new NotificationLinks('https://dmarc.example.test/');
    }

    private function notification(NotificationSeverity $severity): Notification
    {
        return new Notification(
            NotificationEvent::DOMAIN_INACTIVE,
            $severity,
            'example.com is gone from DNS',
            'Three checks found nothing.',
            [['label' => 'Domain', 'value' => 'example.com']],
            '/domains/example.com',
        );
    }
}
