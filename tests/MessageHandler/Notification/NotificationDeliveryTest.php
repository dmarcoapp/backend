<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Notification;

use App\Entity\Notification\Notification;
use App\Entity\Notification\NotificationChannel;
use App\Enum\Notification\NotificationChannelType;
use App\Enum\Notification\NotificationEvent;
use App\Enum\Notification\NotificationSeverity;
use App\MessageHandler\Notification\DeliverNotificationHandler;
use App\Service\Notification\ChannelConfigs;
use App\Service\Notification\Notifier;
use App\Tests\Api\ApiIntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * From a notification to the channels, with the queue running in the test
 * itself, as the test configuration makes it.
 *
 * @internal
 */
#[CoversClass(Notifier::class)]
#[CoversClass(DeliverNotificationHandler::class)]
final class NotificationDeliveryTest extends ApiIntegrationTestCase
{
    private int $requests = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager->createQuery('DELETE FROM '.Notification::class)->execute();
        $this->entityManager->createQuery('DELETE FROM '.NotificationChannel::class)->execute();
        $this->requests = 0;
    }

    public function testSendsToTheEnabledChannelsThatTakeTheKind(): void
    {
        $this->answer(new MockResponse('', ['http_code' => 204]));
        $taking = $this->discord('Taking', [NotificationEvent::DOMAIN_INACTIVE]);
        $this->discord('Not taking', [NotificationEvent::WEEKLY_OVERVIEW]);
        $this->discord('Off', [NotificationEvent::DOMAIN_INACTIVE])->setEnabled(false);
        $this->entityManager->flush();

        $notification = $this->notify(NotificationEvent::DOMAIN_INACTIVE);

        self::assertSame(1, $this->requests);
        self::assertSame([$taking->getId()->toRfc4122()], array_keys($notification->getDeliveries()));
        self::assertSame(Notification::DELIVERY_SENT, $notification->getDeliveries()[$taking->getId()->toRfc4122()]['status']);
        self::assertNotNull($this->reload($taking)->getLastSentAt());
    }

    public function testAccountSecurityNotificationsGoToNoChannel(): void
    {
        $this->answer(new MockResponse('', ['http_code' => 204]));
        $channel = $this->discord('Everything', NotificationEvent::cases());
        $this->entityManager->flush();

        $notification = $this->notify(NotificationEvent::PASSWORD_CHANGED);

        self::assertSame(0, $this->requests);
        self::assertSame([], $notification->getDeliveries());
        self::assertSame([], array_map(static fn (NotificationEvent $event): string => $event->value, array_filter($channel->getEvents(), static fn (NotificationEvent $event): bool => $event->isAccountSecurity())));
    }

    public function testABusyServiceIsTriedAgainAndThenGivenUp(): void
    {
        $this->answer(new MockResponse('down for maintenance', ['http_code' => 503]));
        $channel = $this->discord('Flaky', [NotificationEvent::DOMAIN_INACTIVE]);
        $this->entityManager->flush();

        $notification = $this->notify(NotificationEvent::DOMAIN_INACTIVE);

        self::assertSame(DeliverNotificationHandler::MAX_ATTEMPTS, $this->requests);
        $delivery = $notification->getDeliveries()[$channel->getId()->toRfc4122()];
        self::assertSame(Notification::DELIVERY_FAILED, $delivery['status']);
        self::assertSame('Discord answered 503: down for maintenance', $delivery['error']);
        self::assertSame('Discord answered 503: down for maintenance', $this->reload($channel)->getLastError());
    }

    public function testARefusedWebhookIsNotTriedAgain(): void
    {
        $this->answer(new MockResponse('{"message": "Unknown Webhook"}', ['http_code' => 404]));
        $channel = $this->discord('Deleted', [NotificationEvent::DOMAIN_INACTIVE]);
        $this->entityManager->flush();

        $notification = $this->notify(NotificationEvent::DOMAIN_INACTIVE);

        self::assertSame(1, $this->requests);
        self::assertSame(Notification::DELIVERY_FAILED, $notification->getDeliveries()[$channel->getId()->toRfc4122()]['status']);
    }

    public function testAFaultOfItsOwnIsKeptAsFailedAndNotTriedAgain(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(function (): MockResponse {
            ++$this->requests;

            throw new \RuntimeException('Something inside broke.');
        }));
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $channel = $this->discord('Broken', [NotificationEvent::DOMAIN_INACTIVE]);
        $this->entityManager->flush();

        $notification = $this->notify(NotificationEvent::DOMAIN_INACTIVE);

        self::assertSame(1, $this->requests);
        $delivery = $notification->getDeliveries()[$channel->getId()->toRfc4122()];
        self::assertSame(Notification::DELIVERY_FAILED, $delivery['status']);
        self::assertSame('DMARCo could not prepare it. The server log has the details.', $delivery['error']);
    }

    public function testEmailIsLeftOutWithoutOutgoingMail(): void
    {
        $this->answer(new MockResponse('', ['http_code' => 204]));
        $email = new NotificationChannel(NotificationChannelType::EMAIL, 'Email');
        $email->setEvents([NotificationEvent::DOMAIN_INACTIVE]);
        $this->entityManager->persist($email);
        $this->entityManager->flush();

        $notification = $this->notify(NotificationEvent::DOMAIN_INACTIVE);

        self::assertSame([], $notification->getDeliveries());
    }

    private function answer(MockResponse $response): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(function () use ($response): MockResponse {
            ++$this->requests;

            return clone $response;
        }));
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
    }

    /**
     * @param list<NotificationEvent> $events
     */
    private function discord(string $name, array $events): NotificationChannel
    {
        $channel = new NotificationChannel(NotificationChannelType::DISCORD, $name);
        $channel->setEvents($events);
        self::getContainer()->get(ChannelConfigs::class)->apply($channel, ['webhookUrl' => 'https://discord.com/api/webhooks/1/abc']);
        $this->entityManager->persist($channel);

        return $channel;
    }

    private function reload(NotificationChannel $channel): NotificationChannel
    {
        $stored = $this->entityManager->getRepository(NotificationChannel::class)->find($channel->getId());
        self::assertInstanceOf(NotificationChannel::class, $stored);

        return $stored;
    }

    private function notify(NotificationEvent $event): Notification
    {
        $notification = new Notification($event, NotificationSeverity::WARNING, 'Title', 'Body');
        self::getContainer()->get(Notifier::class)->notify($notification);

        $this->entityManager->clear();
        $stored = $this->entityManager->getRepository(Notification::class)->find($notification->getId());
        self::assertInstanceOf(Notification::class, $stored);

        return $stored;
    }
}
