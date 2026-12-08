<?php

declare(strict_types=1);

namespace App\Tests\Service\IpLookup;

use App\Service\IpLookup\IpLookupUnavailableException;
use App\Service\IpLookup\RdapLookupService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 *
 * @coversNothing
 */
final class RdapLookupServiceTest extends TestCase
{
    public function testLookupThrowsOnInvalidIp(): void
    {
        $service = new RdapLookupService(new MockHttpClient());

        $this->expectException(\InvalidArgumentException::class);

        $service->lookup('invalid-ip');
    }

    public function testLookupReturnsEmptyWhenNoServiceMatches(): void
    {
        $bootstrap = ['services' => [[['198.51.100.0/24'], ['https://rdap.example']]]];
        $httpClient = new MockHttpClient([
            new MockResponse(json_encode($bootstrap)),
        ]);

        $service = new RdapLookupService($httpClient);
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

    public function testLookupSaysWhenTheRegistryCannotAnswer(): void
    {
        $bootstrap = ['services' => [[['192.0.2.0/24'], ['https://rdap.example']]]];
        $service = new RdapLookupService(new MockHttpClient([
            new MockResponse(json_encode($bootstrap)),
            new MockResponse('oops', ['http_code' => 500]),
        ]));

        $this->expectException(IpLookupUnavailableException::class);

        $service->lookup('192.0.2.1');
    }

    public function testLookupSaysWhenTheRegistryListCannotBeRead(): void
    {
        $service = new RdapLookupService(new MockHttpClient([
            new MockResponse('', ['http_code' => 503]),
        ]));

        $this->expectException(IpLookupUnavailableException::class);

        $service->lookup('192.0.2.1');
    }

    public function testLookupReturnsEmptyWhenTheRegistryDoesNotKnowTheAddress(): void
    {
        $bootstrap = ['services' => [[['192.0.2.0/24'], ['https://rdap.example']]]];
        $service = new RdapLookupService(new MockHttpClient([
            new MockResponse(json_encode($bootstrap)),
            new MockResponse('{}', ['http_code' => 404]),
        ]));

        self::assertNull($service->lookup('192.0.2.1')['email']['abuse']);
    }

    public function testLookupAsksTheIpv6RegistryListForAnIpv6Address(): void
    {
        $requested = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;

            return str_ends_with($url, '.json')
                // 2a00:: starts with the same byte as 42.0.0.0/8.
                ? new MockResponse(json_encode(['services' => [
                    [['42.0.0.0/8'], ['https://rdap.apnic.example/']],
                    [['2a00::/12'], ['https://rdap.ripe.example/']],
                ]]))
                : new MockResponse('{}');
        });

        new RdapLookupService($httpClient)->lookup('2a00:1450:4864:20::22a');

        self::assertSame([
            'https://data.iana.org/rdap/ipv6.json',
            'https://rdap.ripe.example/ip/2a00:1450:4864:20::22a',
        ], $requested);
    }

    public function testLookupParsesRdapResponse(): void
    {
        $bootstrap = ['services' => [[['192.0.2.0/24'], ['https://rdap.example']]]];
        $rdap = [
            'name' => 'ExampleNet',
            'country' => 'HU',
            'entities' => [
                [
                    'roles' => ['abuse'],
                    'vcardArray' => [null, [
                        ['email', [], [], 'abuse@example.com'],
                    ]],
                ],
                [
                    'roles' => ['technical'],
                    'vcardArray' => [null, [
                        ['email', [], [], ['tech@example.com']],
                    ]],
                    'entities' => [
                        [
                            'roles' => ['abuse'],
                            'vcardArray' => [null, [
                                ['email', [], [], 'nested-abuse@example.com'],
                            ]],
                        ],
                    ],
                ],
            ],
        ];

        $httpClient = new MockHttpClient([
            new MockResponse(json_encode($bootstrap)),
            new MockResponse(json_encode($rdap)),
        ]);

        $service = new RdapLookupService($httpClient);
        $result = $service->lookup('192.0.2.1');

        self::assertSame('ExampleNet', $result['name']);
        self::assertSame('HU', $result['country']);
        self::assertSame('abuse@example.com', $result['email']['abuse']);
        self::assertSame('tech@example.com', $result['email']['tech']);
    }

    public function testLookupSkipsGenericNetworkName(): void
    {
        $bootstrap = ['services' => [[['192.0.2.0/24'], ['https://rdap.example']]]];
        $rdap = [
            'name' => 'WORLD ISP NETWORK',
            'country' => 'US',
            'entities' => [],
        ];

        $httpClient = new MockHttpClient([
            new MockResponse(json_encode($bootstrap)),
            new MockResponse(json_encode($rdap)),
        ]);

        $service = new RdapLookupService($httpClient);
        $result = $service->lookup('192.0.2.1');

        self::assertNull($result['name']);
        self::assertSame('US', $result['country']);
    }

    public function testLookupFetchesTheRegistryListOncePerAddressFamily(): void
    {
        $bootstrap = ['services' => [[['192.0.2.0/24'], ['https://rdap.example']]]];
        $httpClient = new MockHttpClient([
            new MockResponse(json_encode($bootstrap)),
            new MockResponse('{"country": "NL"}'),
            new MockResponse('{"country": "DE"}'),
        ]);
        $service = new RdapLookupService($httpClient);

        self::assertSame('NL', $service->lookup('192.0.2.1')['country']);
        self::assertSame('DE', $service->lookup('192.0.2.2')['country']);
        self::assertSame(3, $httpClient->getRequestsCount());
    }
}
