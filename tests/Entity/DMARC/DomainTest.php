<?php

declare(strict_types=1);

namespace App\Tests\Entity\DMARC;

use App\Entity\DMARC\Domain;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(Domain::class)]
final class DomainTest extends TestCase
{
    public function testThreeDailyMissesMarkTheDomainInactive(): void
    {
        $domain = new Domain('example.com');
        $start = new \DateTimeImmutable('2026-12-01 03:00:00');

        $domain->recordMissingFromDns($start);
        $domain->recordMissingFromDns($start->modify('+1 day'));
        self::assertFalse($domain->isInactive());

        $third = $start->modify('+2 days');
        $domain->recordMissingFromDns($third);

        self::assertTrue($domain->isInactive());
        self::assertEquals($third, $domain->getInactiveSince());
        self::assertEquals($start, $domain->getMissingSince());

        // A later miss keeps the time it became inactive.
        $domain->recordMissingFromDns($start->modify('+3 days'));
        self::assertEquals($third, $domain->getInactiveSince());
    }

    public function testChecksOnTheSameDayDoNotMarkItInactiveSooner(): void
    {
        $domain = new Domain('example.com');
        $start = new \DateTimeImmutable('2026-12-01 03:00:00');

        $domain->recordMissingFromDns($start);
        $domain->recordMissingFromDns($start->modify('+1 minute'));
        $domain->recordMissingFromDns($start->modify('+2 minutes'));
        $domain->recordMissingFromDns($start->modify('+1 day'));

        self::assertSame(4, $domain->getMissingCheckCount());
        self::assertFalse($domain->isInactive());

        $domain->recordMissingFromDns($start->modify('+2 days'));
        self::assertTrue($domain->isInactive());
    }

    public function testFindingTheDomainEndsTheRun(): void
    {
        $domain = new Domain('example.com');
        $start = new \DateTimeImmutable('2026-12-01 03:00:00');

        $domain->recordMissingFromDns($start);
        $domain->recordMissingFromDns($start->modify('+1 day'));
        $domain->recordFoundInDns();
        $domain->recordMissingFromDns($start->modify('+2 days'));

        self::assertSame(1, $domain->getMissingCheckCount());
        self::assertFalse($domain->isInactive());
    }
}
