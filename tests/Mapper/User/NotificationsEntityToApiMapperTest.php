<?php

declare(strict_types=1);

namespace App\Tests\Mapper\User;

use App\DTO\Output\User\NotificationsApi;
use App\Entity\Notification\NotificationChannel;
use App\Entity\User\User;
use App\Enum\Notification\NotificationChannelType;
use App\Enum\Notification\NotificationEvent;
use App\Repository\Notification\NotificationChannelRepository;
use App\Mapper\User\NotificationsEntityToApiMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(NotificationsEntityToApiMapper::class)]
final class NotificationsEntityToApiMapperTest extends TestCase
{
    public function testLoadAndPopulateMapsNotificationFields(): void
    {
        $user = new User();
        $user
            ->setName('Example User')
            ->setEmail('user@example.com')
            ->setUnusualNewLoginNotificationEnabled(true)
        ;

        $withoutWeekly = new NotificationChannel(NotificationChannelType::EMAIL, 'Email');
        $off = new NotificationChannel(NotificationChannelType::EMAIL, 'Off');
        $off->setEvents([NotificationEvent::WEEKLY_OVERVIEW])->setEnabled(false);

        $channels = $this->createStub(NotificationChannelRepository::class);
        $channels->method('findByType')->willReturn([$withoutWeekly, $off]);
        $mapper = new NotificationsEntityToApiMapper($channels);

        $dto = $mapper->load($user, NotificationsApi::class, []);
        $mapped = $mapper->populate($user, $dto, []);

        self::assertSame($dto, $mapped);
        self::assertTrue($dto->unusualNewLoginNotificationEnabled);
        self::assertFalse($dto->weeklyOverviewNotificationEnabled);
    }

    public function testTheWeeklySwitchIsOnWhileAnEmailChannelTakesIt(): void
    {
        $channel = new NotificationChannel(NotificationChannelType::EMAIL, 'Email');
        $channel->setEvents([NotificationEvent::WEEKLY_OVERVIEW]);

        $channels = $this->createStub(NotificationChannelRepository::class);
        $channels->method('findByType')->willReturn([$channel]);
        $mapper = new NotificationsEntityToApiMapper($channels);

        $dto = $mapper->populate(new User(), new NotificationsApi(), []);

        self::assertTrue($dto->weeklyOverviewNotificationEnabled);
    }
}
