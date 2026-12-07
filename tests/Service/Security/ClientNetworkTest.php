<?php

declare(strict_types=1);

namespace App\Tests\Service\Security;

use App\Service\Security\ClientNetwork;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ClientNetwork::class)]
final class ClientNetworkTest extends TestCase
{
    public function testCountsAnIpv4AddressAlone(): void
    {
        self::assertSame('203.0.113.7', ClientNetwork::key('203.0.113.7'));
        self::assertNotSame(ClientNetwork::key('203.0.113.7'), ClientNetwork::key('203.0.113.8'));
    }

    public function testCountsIpv6AddressesByTheirSlash64(): void
    {
        self::assertSame('2001:db8:1:2::/64', ClientNetwork::key('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
        self::assertSame(ClientNetwork::key('2001:db8:1:2::1'), ClientNetwork::key('2001:db8:1:2:ffff::9'));
        self::assertNotSame(ClientNetwork::key('2001:db8:1:2::1'), ClientNetwork::key('2001:db8:1:3::1'));
    }

    public function testKeepsAnythingElseAsItIs(): void
    {
        self::assertSame('unknown', ClientNetwork::key(null));
        self::assertSame('not an address', ClientNetwork::key('not an address'));
    }
}
