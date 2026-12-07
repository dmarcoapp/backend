<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Notification\Notification;
use App\Repository\Notification\NotificationChannelRepository;
use App\Service\Notification\NotificationFactory;
use App\Service\Notification\Notifier;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * A Notifier for unit tests that keeps what it was given instead of storing
 * it, with no channels to send to.
 */
final class NotificationRecorder
{
    /**
     * @var list<Notification>
     */
    public array $notifications = [];

    public function notifier(): Notifier
    {
        $entityManager = self::stub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof Notification) {
                $this->notifications[] = $entity;
            }
        });

        $channels = self::stub(NotificationChannelRepository::class);
        $channels->method('findTaking')->willReturn([]);

        $bus = self::stub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        return new Notifier($entityManager, $channels, $bus, new NullLogger(), PlatformSettingsTestFactory::provider());
    }

    /**
     * A factory without the email templates, so the weekly overview carries
     * no details.
     */
    public static function factory(): NotificationFactory
    {
        return new NotificationFactory(new Environment(new ArrayLoader()));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return \PHPUnit\Framework\MockObject\Stub&T
     */
    private static function stub(string $class): object
    {
        // TestCase::createStub() is static but protected.
        return new \ReflectionMethod(TestCase::class, 'createStub')->invoke(null, $class);
    }
}
