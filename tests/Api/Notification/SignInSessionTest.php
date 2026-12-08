<?php

declare(strict_types=1);

namespace App\Tests\Api\Notification;

use App\Entity\Notification\Notification;
use App\Entity\User\AuthLog;
use App\Enum\Notification\NotificationEvent;
use App\Security\Authentication\SignInSession;
use App\Tests\Api\ApiIntegrationTestCase;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * A sign-in keeps its id through refreshes and a password change, and only a
 * password, not a refresh, counts as signing in from a new address.
 *
 * @internal
 */
#[CoversClass(SignInSession::class)]
final class SignInSessionTest extends ApiIntegrationTestCase
{
    private const string EMAIL = 'owner@example.com';
    private const string PASSWORD = 'Str0ngPassw0rd!@#';
    private const string HOME = '198.51.100.7';
    private const string ELSEWHERE = '203.0.113.9';

    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager->createQuery('DELETE FROM '.Notification::class)->execute();
        $this->entityManager->createQuery('DELETE FROM '.AuthLog::class)->execute();
        $this->removeAccounts();
        $this->createAccount(self::EMAIL, self::PASSWORD);
    }

    public function testANewAddressOnlyInforms(): void
    {
        $owner = $this->signIn(self::HOME);
        $this->signIn(self::ELSEWHERE);

        $list = $this->send('GET', '/v1/notifications', $owner['token']);
        self::assertSame([NotificationEvent::LOGIN_UNUSUAL->value], array_column($list['body']['items'], 'event'));
        self::assertSame(['unseen' => 1], $this->send('GET', '/v1/notifications/summary', $owner['token'])['body']);
    }

    public function testASignInKeepsItsIdThroughRefreshesAndAPasswordChange(): void
    {
        $first = $this->signIn(self::HOME);
        $session = $this->claim($first['token']);
        self::assertNotNull($session);

        $refreshed = $this->refresh($first['refresh_token'], self::HOME);
        self::assertSame($session, $this->claim($refreshed['token']));

        $changed = $this->send('PATCH', '/v1/user/profile', $refreshed['token'], [
            'currentPassword' => self::PASSWORD,
            'password' => 'An0therStr0ngPass!@#',
        ]);
        self::assertSame(200, $changed['status']);
        self::assertSame($session, $this->claim($changed['body']['token']));
        self::assertSame($session, $this->claim($this->refresh($changed['body']['refresh_token'], self::HOME)['token']));

        self::assertNotSame($session, $this->claim($this->signIn(self::HOME, 'An0therStr0ngPass!@#')['token']));
    }

    public function testARefreshFromANewAddressIsNotASignIn(): void
    {
        $this->signIn(self::HOME);
        $second = $this->signIn(self::HOME);

        $this->refresh($second['refresh_token'], self::ELSEWHERE);

        self::assertSame(0, $this->entityManager->getRepository(Notification::class)->count([]));
        self::assertSame(2, $this->entityManager->getRepository(AuthLog::class)->count([]));
    }

    /**
     * @return array{token: string, refresh_token: string}
     */
    private function signIn(string $ip, string $password = self::PASSWORD): array
    {
        $request = Request::create('/v1/auth/login_check', 'POST', server: ['REMOTE_ADDR' => $ip], content: json_encode(
            ['password' => $password, 'username' => self::EMAIL],
            JSON_THROW_ON_ERROR,
        ));
        $request->headers->set('Content-Type', 'application/json');
        $response = self::$kernel->handle($request);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{token: string, refresh_token: string}
     */
    private function refresh(string $refreshToken, string $ip): array
    {
        $request = Request::create('/v1/auth/token_refresh', 'POST', server: ['REMOTE_ADDR' => $ip], content: json_encode(
            ['refresh_token' => $refreshToken],
            JSON_THROW_ON_ERROR,
        ));
        $request->headers->set('Content-Type', 'application/json');
        $response = self::$kernel->handle($request);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function claim(string $token): ?string
    {
        $payload = self::getContainer()->get(JWTEncoderInterface::class)->decode($token);

        return $payload[SignInSession::CLAIM] ?? null;
    }

    /**
     * @param null|array<string, mixed> $payload
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function send(string $method, string $uri, string $token, ?array $payload = null): array
    {
        $response = $this->requestJson($method, $uri, $payload, $this->authorizeHeaders($token));

        return [
            'body' => json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
            'status' => $response->getStatusCode(),
        ];
    }
}
