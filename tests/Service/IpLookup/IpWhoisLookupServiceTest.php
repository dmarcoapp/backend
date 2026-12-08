<?php

declare(strict_types=1);

namespace App\Tests\Service\IpLookup;

use App\Service\IpLookup\IpLookupUnavailableException;
use App\Service\IpLookup\IpWhoisLookupService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[CoversClass(IpWhoisLookupService::class)]
final class IpWhoisLookupServiceTest extends TestCase
{
    public function testLookupThrowsOnInvalidIp(): void
    {
        $service = new IpWhoisLookupService(new MockHttpClient());

        $this->expectException(\InvalidArgumentException::class);

        $service->lookup('invalid-ip');
    }

    public function testLookupUsesHttps(): void
    {
        $requestedUrl = null;
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requestedUrl): MockResponse {
            $requestedUrl = $url;

            return new MockResponse(json_encode(['success' => false], JSON_THROW_ON_ERROR));
        });

        new IpWhoisLookupService($httpClient)->lookup('192.0.2.1');

        self::assertSame('https://ipwho.is/192.0.2.1', $requestedUrl);
    }

    public function testLookupReturnsEmptyWhenTheAddressIsNotFound(): void
    {
        $service = new IpWhoisLookupService(new MockHttpClient([
            new MockResponse('oops', ['http_code' => 404]),
        ]));

        self::assertNull($service->lookup('192.0.2.1')['name']);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function unavailableProvider(): iterable
    {
        yield 'server error' => [new MockResponse('oops', ['http_code' => 500])];
        yield 'rate limited' => [new MockResponse('slow down', ['http_code' => 429])];
        yield 'timed out' => [new MockResponse('', ['error' => 'Idle timeout reached'])];
        yield 'not JSON' => [new MockResponse('<html>')];
    }

    #[DataProvider('unavailableProvider')]
    public function testLookupSaysWhenTheServiceCannotAnswer(MockResponse $response): void
    {
        $this->expectException(IpLookupUnavailableException::class);

        new IpWhoisLookupService(new MockHttpClient([$response]))->lookup('192.0.2.1');
    }

    public function testLookupReturnsEmptyWhenSuccessFalse(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse(json_encode(['success' => false], JSON_THROW_ON_ERROR)),
        ]);

        $service = new IpWhoisLookupService($httpClient);
        $result = $service->lookup('192.0.2.1');

        self::assertSame([
            'name' => null,
            'country' => null,
            'email' => [
                'abuse' => null,
                'tech' => null,
            ],
        ], $result);
    }

    public function testLookupParsesNameAndCountry(): void
    {
        $payload = [
            'success' => true,
            'country' => 'United States',
            'connection' => [
                'org' => 'Google LLC',
            ],
        ];

        $httpClient = new MockHttpClient([
            new MockResponse(json_encode($payload, JSON_THROW_ON_ERROR)),
        ]);

        $service = new IpWhoisLookupService($httpClient);
        $result = $service->lookup('8.8.4.4');

        self::assertSame('Google LLC', $result['name']);
        self::assertSame('United States', $result['country']);
        self::assertNull($result['email']['abuse']);
        self::assertNull($result['email']['tech']);
    }
}
