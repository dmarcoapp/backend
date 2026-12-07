<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\DTO\Input\Notification\NotificationChannelInput;
use App\Enum\Notification\NotificationChannelType;
use App\Enum\Notification\NotificationEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\Choice;

/**
 * The input lists its choices by hand, as attributes need constants, so they
 * are checked against the enums here.
 *
 * @internal
 */
#[CoversClass(NotificationEvent::class)]
final class NotificationEnumsTest extends TestCase
{
    public function testTheInputOffersEveryTypeAndEveryRoutableEvent(): void
    {
        $typeChoice = new \ReflectionProperty(NotificationChannelInput::class, 'type')->getAttributes(Choice::class)[0]->newInstance();
        self::assertSame(array_column(NotificationChannelType::cases(), 'value'), $typeChoice->choices);

        $all = new \ReflectionProperty(NotificationChannelInput::class, 'events')->getAttributes(All::class)[0]->newInstance();
        $eventChoice = $all->constraints[0];
        self::assertInstanceOf(Choice::class, $eventChoice);
        self::assertSame(array_values(array_column(array_filter(NotificationEvent::cases(), static fn (NotificationEvent $event): bool => $event->isRoutable()), 'value')), $eventChoice->choices);
    }

    public function testAccountSecurityEventsAreNotRoutable(): void
    {
        foreach (NotificationEvent::cases() as $event) {
            self::assertSame(!$event->isAccountSecurity(), $event->isRoutable(), $event->value);
            self::assertNotSame('', $event->label());
            self::assertNotSame('', $event->description());
        }
    }
}
