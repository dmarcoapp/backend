<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Notification\NotificationChannel;
use App\Entity\User\User;
use App\Enum\Notification\NotificationChannelType;
use App\Enum\Notification\NotificationEvent;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * @internal
 *
 * @coversNothing
 */
final class ProfileControllerTest extends ApiIntegrationTestCase
{
    public function testPatchUpdatesNameAndPassword(): void
    {
        $this->createAccount('profile@example.com', 'Str0ngPassw0rd!@#', 'Profile User');

        $token = $this->login('profile@example.com', 'Str0ngPassw0rd!@#');

        $response = $this->requestJson(
            method: 'PATCH',
            uri: '/v1/user/profile',
            payload: [
                'currentPassword' => 'Str0ngPassw0rd!@#',
                'name' => 'Profile User Updated',
                'password' => 'N3wStr0ngPass!@#',
            ],
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'profile@example.com']);
        self::assertNotNull($user);
        self::assertSame('Profile User Updated', $user->getName());

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($user, 'N3wStr0ngPass!@#'));
    }

    public function testPatchRejectsPasswordChangeWithoutCurrentPassword(): void
    {
        $this->createAccount('no-current@example.com', 'Str0ngPassw0rd!@#');

        $token = $this->login('no-current@example.com', 'Str0ngPassw0rd!@#');

        $response = $this->requestJson(
            method: 'PATCH',
            uri: '/v1/user/profile',
            payload: ['password' => 'N3wStr0ngPass!@#'],
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertTrue($this->passwordIsUnchanged('no-current@example.com', 'Str0ngPassw0rd!@#'));
    }

    public function testPatchRejectsPasswordChangeWithWrongCurrentPassword(): void
    {
        $this->createAccount('wrong-current@example.com', 'Str0ngPassw0rd!@#');

        $token = $this->login('wrong-current@example.com', 'Str0ngPassw0rd!@#');

        $response = $this->requestJson(
            method: 'PATCH',
            uri: '/v1/user/profile',
            payload: [
                'currentPassword' => 'N0tTheCurr3ntOne!@#',
                'password' => 'N3wStr0ngPass!@#',
            ],
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertTrue($this->passwordIsUnchanged('wrong-current@example.com', 'Str0ngPassw0rd!@#'));
    }

    public function testPatchUpdatesNameWithoutCurrentPassword(): void
    {
        $this->createAccount('name-only@example.com', 'Str0ngPassw0rd!@#', 'Name Only');

        $token = $this->login('name-only@example.com', 'Str0ngPassw0rd!@#');

        $response = $this->requestJson(
            method: 'PATCH',
            uri: '/v1/user/profile',
            payload: ['name' => 'Renamed'],
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'name-only@example.com']);
        self::assertNotNull($user);
        self::assertSame('Renamed', $user->getName());
    }

    public function testGetAndPatchNotifications(): void
    {
        $this->createAccount('notifications@example.com', 'Str0ngPassw0rd!@#');

        $token = $this->login('notifications@example.com', 'Str0ngPassw0rd!@#');

        $getResponse = $this->requestJson(
            method: 'GET',
            uri: '/v1/user/notifications',
            headers: $this->authorizeHeaders($token),
        );

        self::assertSame(200, $getResponse->getStatusCode(), (string) $getResponse->getContent());
        $getPayload = json_decode((string) $getResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($getPayload['unusualNewLoginNotificationEnabled'] ?? false);
        // The test database has no email channel, which the migration adds.
        self::assertFalse($getPayload['weeklyOverviewNotificationEnabled'] ?? true);

        $on = $this->patchNotifications($token, ['weeklyOverviewNotificationEnabled' => true]);
        self::assertTrue($on['weeklyOverviewNotificationEnabled']);
        $channels = $this->entityManager->getRepository(NotificationChannel::class)->findBy(['type' => NotificationChannelType::EMAIL]);
        self::assertCount(1, $channels);
        self::assertTrue($channels[0]->takes(NotificationEvent::WEEKLY_OVERVIEW));

        $off = $this->patchNotifications($token, [
            'unusualNewLoginNotificationEnabled' => false,
            'weeklyOverviewNotificationEnabled' => false,
        ]);
        self::assertFalse($off['unusualNewLoginNotificationEnabled']);
        self::assertFalse($off['weeklyOverviewNotificationEnabled']);

        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'notifications@example.com']);
        self::assertNotNull($user);
        self::assertFalse($user->isUnusualNewLoginNotificationEnabled());
        $channel = $this->entityManager->getRepository(NotificationChannel::class)->findOneBy(['type' => NotificationChannelType::EMAIL]);
        self::assertNotNull($channel);
        self::assertFalse($channel->takes(NotificationEvent::WEEKLY_OVERVIEW));
        // The other kinds the channel takes stay.
        self::assertTrue($channel->takes(NotificationEvent::MAILBOX_FAILING));
    }

    /**
     * @param array<string, bool> $payload
     *
     * @return array<string, mixed>
     */
    private function patchNotifications(string $token, array $payload): array
    {
        $response = $this->requestJson(method: 'PATCH', uri: '/v1/user/notifications', payload: $payload, headers: $this->authorizeHeaders($token));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testGetReturnsTooManyRequestsWhenLoggedInRateLimited(): void
    {
        $this->createAccount('rate-limit-profile@example.com', 'Str0ngPassw0rd!@#');

        $token = $this->login('rate-limit-profile@example.com', 'Str0ngPassw0rd!@#');
        self::ensureKernelShutdown();

        $response = $this->requestJson(
            method: 'GET',
            uri: '/v1/user/profile',
            headers: $this->authorizeHeaders($token),
            configureContainer: function (ContainerInterface $container): void {
                $container->set('limiter.logged_in_interaction', $this->mockRejectedLimiterFactory());
            },
        );

        self::assertSame(429, $response->getStatusCode(), (string) $response->getContent());
    }

    private function passwordIsUnchanged(string $email, string $expectedPassword): bool
    {
        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user);

        return self::getContainer()->get(UserPasswordHasherInterface::class)
            ->isPasswordValid($user, $expectedPassword);
    }
}
