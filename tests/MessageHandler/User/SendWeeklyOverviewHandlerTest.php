<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\User;

use App\Entity\User\User;
use App\Enum\Notification\NotificationEvent;
use App\Message\User\SendWeeklyOverview;
use App\MessageHandler\User\SendWeeklyOverviewHandler;
use App\Repository\DMARC\DomainRepository;
use App\Repository\DMARC\FailureReportRepository;
use App\Repository\DMARC\ReportRepository;
use App\Repository\TLS\TlsReportRepository;
use App\Repository\User\UserRepository;
use App\Service\User\DMARC\WeeklyOverviewProvider;
use App\Tests\Support\NotificationRecorder;
use App\Tests\Support\PlatformSettingsTestFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[CoversClass(SendWeeklyOverviewHandler::class)]
final class SendWeeklyOverviewHandlerTest extends TestCase
{
    public function testHandlerReturnsEarlyWithoutAnAccount(): void
    {
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects(self::once())->method('findAccount')->willReturn(null);

        $recorder = new NotificationRecorder();
        $handler = new SendWeeklyOverviewHandler(
            $userRepository,
            new \ReflectionClass(WeeklyOverviewProvider::class)->newInstanceWithoutConstructor(),
            NotificationRecorder::factory(),
            $recorder->notifier(),
        );

        $handler(new SendWeeklyOverview());

        self::assertSame([], $recorder->notifications);
    }

    public function testHandlerSkipsAnAccountYoungerThanAWeek(): void
    {
        $user = new User();
        $user
            ->setEmail('weekly-new@example.com')
            ->setName('Weekly New')
            ->setCreatedAt(new \DateTimeImmutable('-3 days', new \DateTimeZone('UTC')))
        ;

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects(self::once())->method('findAccount')->willReturn($user);

        $recorder = new NotificationRecorder();
        $handler = new SendWeeklyOverviewHandler(
            $userRepository,
            new \ReflectionClass(WeeklyOverviewProvider::class)->newInstanceWithoutConstructor(),
            NotificationRecorder::factory(),
            $recorder->notifier(),
        );

        $handler(new SendWeeklyOverview());

        self::assertSame([], $recorder->notifications);
    }

    public function testHandlerKeepsTheWeeklyOverviewAsANotification(): void
    {
        $user = new User();
        $user
            ->setEmail('weekly@example.com')
            ->setName('Weekly User')
            ->setCreatedAt(new \DateTimeImmutable('-8 days', new \DateTimeZone('UTC')))
        ;

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects(self::once())->method('findAccount')->willReturn($user);

        $reportRepository = $this->createStub(ReportRepository::class);
        $reportRepository->method('getFailingSources')->willReturn([]);
        $reportRepository->method('getTrafficByDomain')->willReturn([]);
        $reportRepository->method('getLatestPolicyByDomain')->willReturn([]);
        $reportRepository->method('getTopReportingOrganizationsInDatePeriod')->willReturn([]);
        $reportRepository->method('getReportCountInDatePeriod')->willReturn(0);

        $domainRepository = $this->createStub(DomainRepository::class);
        $domainRepository->method('findBy')->willReturn([]);

        $recorder = new NotificationRecorder();
        $handler = new SendWeeklyOverviewHandler(
            $userRepository,
            new WeeklyOverviewProvider(
                $reportRepository,
                $domainRepository,
                PlatformSettingsTestFactory::intakeAddresses(PlatformSettingsTestFactory::gatewaySettings('postbox-token', 'aggregate-reports.example.test')),
                new MockClock('2026-10-20 06:00:00 UTC'),
                $this->createStub(TlsReportRepository::class),
                $this->createStub(FailureReportRepository::class),
                PlatformSettingsTestFactory::intakeStatus(),
                PlatformSettingsTestFactory::releaseChecker(),
            ),
            NotificationRecorder::factory(),
            $recorder->notifier(),
        );

        $handler(new SendWeeklyOverview());

        self::assertCount(1, $recorder->notifications);
        $notification = $recorder->notifications[0];
        self::assertSame(NotificationEvent::WEEKLY_OVERVIEW, $notification->getEvent());
        self::assertStringEndsWith('no reports received', $notification->getTitle());
        self::assertSame('/dashboard', $notification->getLinkPath());
    }
}
