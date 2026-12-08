<?php

declare(strict_types=1);

namespace App\Tests\Service\Notification;

use App\Entity\DMARC\Domain;
use App\Enum\Notification\NotificationSeverity;
use App\Service\Notification\NotificationFactory;
use App\Tests\Service\User\DMARC\WeeklyOverviewFixture;
use App\Tests\Support\NotificationRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * @internal
 */
#[CoversClass(NotificationFactory::class)]
final class NotificationFactoryTest extends TestCase
{
    public function testWeeklyOverviewNamesTheFirstThingToLookAtAndLinksTheDomain(): void
    {
        $notification = NotificationRecorder::factory()->weeklyOverview(WeeklyOverviewFixture::needingAttention(), 'weekly@example.test');

        self::assertSame(NotificationSeverity::WARNING, $notification->getSeverity());
        self::assertStringContainsString('Needs attention: example.org.', $notification->getBody());
        self::assertStringContainsString('First to look at: 956 messages DKIM-signed by mailer.example, not by example.org.', $notification->getBody());
        self::assertSame('/domains/0192e0c4-0000-7000-8000-000000000001', $notification->getLinkPath());

        $labels = array_column($notification->getFacts(), 'value', 'label');
        self::assertSame('968', $labels['Rejected or quarantined']);
        self::assertSame('57', $labels['Aggregate reports']);
    }

    public function testWeeklyOverviewNamesOnlyTheFirstFewDomains(): void
    {
        $factory = NotificationRecorder::factory();

        $three = $factory->weeklyOverview(WeeklyOverviewFixture::manyDomainsNeedingAttention(3), 'weekly@example.test');
        self::assertStringContainsString('Needs attention: d1.example, d2.example, d3.example.', $three->getBody());

        $many = $factory->weeklyOverview(WeeklyOverviewFixture::manyDomainsNeedingAttention(20), 'weekly@example.test');
        self::assertStringContainsString('Needs attention: d1.example, d2.example, d3.example, and 17 more.', $many->getBody());
        self::assertStringNotContainsString('d4.example', $many->getBody());
        self::assertSame('/dashboard', $many->getLinkPath());
    }

    public function testWeeklyOverviewBlamesAFailingMailboxForMissingReports(): void
    {
        $notification = NotificationRecorder::factory()->weeklyOverview(WeeklyOverviewFixture::withoutReportsAndAFailingMailbox(), 'weekly@example.test');

        self::assertSame(NotificationSeverity::WARNING, $notification->getSeverity());
        self::assertStringContainsString('DMARCo cannot read the mailboxes "Reports" and "Backup", which is the likely reason.', $notification->getBody());
        self::assertSame('/platform?tab=intake', $notification->getLinkPath());
    }

    public function testWeeklyOverviewMentionsAMailboxTroubleAndANewRelease(): void
    {
        $notification = NotificationRecorder::factory()->weeklyOverview(WeeklyOverviewFixture::changesAndAFailingMailbox(), 'weekly@example.test');

        self::assertSame(NotificationSeverity::WARNING, $notification->getSeverity());
        self::assertStringContainsString('DMARCo cannot read the mailbox "Reports", so some reports may be missing.', $notification->getBody());
        self::assertStringContainsString('DMARCo 0.11 is out.', $notification->getBody());
        self::assertSame('/dashboard', $notification->getLinkPath());
        $labels = array_column($notification->getFacts(), 'value', 'label');
        self::assertSame('3', $labels['TLS reports']);
    }

    public function testInactiveDomainLinksToTheDomainById(): void
    {
        $domain = new Domain('gone.example');
        $id = Uuid::v7();
        new \ReflectionProperty(Domain::class, 'id')->setValue($domain, $id);

        self::assertSame('/domains/'.$id->toRfc4122(), NotificationRecorder::factory()->domainInactive($domain)->getLinkPath());
    }
}
