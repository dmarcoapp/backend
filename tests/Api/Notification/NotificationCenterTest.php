<?php

declare(strict_types=1);

namespace App\Tests\Api\Notification;

use App\Entity\Notification\Notification;
use App\Enum\Notification\NotificationEvent;
use App\Enum\Notification\NotificationSeverity;
use App\Tests\Api\ApiIntegrationTestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class NotificationCenterTest extends ApiIntegrationTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager->createQuery('DELETE FROM '.Notification::class)->execute();
        $this->removeAccounts();
        $this->createAccount('center@example.com', 'Str0ngPassw0rd!@#');
        $this->token = $this->login('center@example.com', 'Str0ngPassw0rd!@#');
    }

    public function testListsNewestFirstAndCountsTheUnseen(): void
    {
        $older = $this->store(NotificationEvent::DOMAIN_INACTIVE, '-2 hours');
        $newer = $this->store(NotificationEvent::MAILBOX_FAILING, '-1 hour');

        $list = $this->call('GET', '/v1/notifications');
        self::assertSame(200, $list['status']);
        self::assertSame([$newer->getId()->toRfc4122(), $older->getId()->toRfc4122()], array_column($list['body']['items'], 'id'));
        self::assertSame('mailbox_failing', $list['body']['items'][0]['event']);
        self::assertSame([['label' => 'Domain', 'value' => 'example.com']], $list['body']['items'][0]['facts']);

        $summary = $this->call('GET', '/v1/notifications/summary');
        self::assertSame(2, $summary['body']['unseen']);
        self::assertSame([], $summary['body']['unacknowledged']);

        $filtered = $this->call('GET', '/v1/notifications?filter[eq:event]=domain_inactive');
        self::assertSame([$older->getId()->toRfc4122()], array_column($filtered['body']['items'], 'id'));
    }

    public function testMarksOneOrEverythingUpToTheNewestShownSeen(): void
    {
        $first = $this->store(NotificationEvent::DOMAIN_INACTIVE, '-3 hours');
        $second = $this->store(NotificationEvent::DOMAIN_INACTIVE, '-2 hours');
        $third = $this->store(NotificationEvent::DOMAIN_INACTIVE, '-1 hour');

        $seen = $this->call('POST', '/v1/notifications/'.$first->getId()->toRfc4122().'/seen');
        self::assertSame(200, $seen['status']);
        self::assertNotNull($seen['body']['seenAt']);
        self::assertSame(2, $this->call('GET', '/v1/notifications/summary')['body']['unseen']);

        // The third arrived after the list the operator saw was loaded.
        $marked = $this->call('POST', '/v1/notifications/seen', ['upTo' => $second->getId()->toRfc4122()]);
        self::assertSame(['marked' => 1], $marked['body']);

        $unseen = $this->call('GET', '/v1/notifications?unseen=1');
        self::assertSame([$third->getId()->toRfc4122()], array_column($unseen['body']['items'], 'id'));
    }

    public function testAccountSecurityNotificationsWaitForAConfirmation(): void
    {
        $login = $this->store(NotificationEvent::LOGIN_UNUSUAL, '-1 hour');
        $this->store(NotificationEvent::DOMAIN_INACTIVE, '-30 minutes');

        $summary = $this->call('GET', '/v1/notifications/summary');
        self::assertSame([$login->getId()->toRfc4122()], array_column($summary['body']['unacknowledged'], 'id'));
        self::assertTrue($summary['body']['unacknowledged'][0]['needsAcknowledgment']);

        // Seeing it is not confirming it.
        $this->call('POST', '/v1/notifications/'.$login->getId()->toRfc4122().'/seen');
        self::assertCount(1, $this->call('GET', '/v1/notifications/summary')['body']['unacknowledged']);

        $acknowledged = $this->call('POST', '/v1/notifications/'.$login->getId()->toRfc4122().'/acknowledge');
        self::assertSame(200, $acknowledged['status']);
        self::assertFalse($acknowledged['body']['needsAcknowledgment']);
        self::assertSame([], $this->call('GET', '/v1/notifications/summary')['body']['unacknowledged']);
    }

    public function testAPasswordChangeIsKeptForTheDashboard(): void
    {
        $response = $this->call('PATCH', '/v1/user/profile', [
            'currentPassword' => 'Str0ngPassw0rd!@#',
            'password' => 'An0therStr0ngPass!@#',
        ]);
        self::assertSame(200, $response['status'], json_encode($response['body'], JSON_THROW_ON_ERROR));

        $this->entityManager->clear();
        $stored = $this->entityManager->getRepository(Notification::class)->findBy(['event' => NotificationEvent::PASSWORD_CHANGED]);
        self::assertCount(1, $stored);
        self::assertSame([], $stored[0]->getDeliveries());
    }

    public function testNeedsSigningIn(): void
    {
        self::assertSame(401, $this->requestJson('GET', '/v1/notifications/summary')->getStatusCode());
    }

    private function store(NotificationEvent $event, string $ago): Notification
    {
        $notification = new Notification($event, NotificationSeverity::WARNING, 'Title', 'Body', [['label' => 'Domain', 'value' => 'example.com']], '/domains/example.com');
        new \ReflectionProperty(Notification::class, 'createdAt')->setValue($notification, new \DateTimeImmutable($ago, new \DateTimeZone('UTC')));
        $this->entityManager->persist($notification);
        $this->entityManager->flush();

        return $notification;
    }

    /**
     * @return array{body: mixed, status: int}
     */
    private function call(string $method, string $uri, ?array $payload = null): array
    {
        $response = $this->requestJson(method: $method, uri: $uri, payload: $payload, headers: $this->authorizeHeaders($this->token));
        $content = (string) $response->getContent();

        return [
            'body' => '' === $content ? null : json_decode($content, true, 512, JSON_THROW_ON_ERROR),
            'status' => $response->getStatusCode(),
        ];
    }
}
