<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\DMARC\Domain;
use App\Entity\DMARC\FailureReport;
use App\Entity\DMARC\Report;
use App\Entity\DMARC\ReportRecord;
use App\Entity\Email\Email;
use App\Entity\TLS\TlsReport;
use App\Entity\TLS\TlsReportPolicy;
use App\Entity\User\User;
use App\Service\User\TwoFactor\TwoFactorService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\String\ByteString;

abstract class ApiIntegrationTestCase extends ApiTestCase
{
    protected EntityManagerInterface $entityManager;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $dbPath = \dirname(__DIR__, 2).'/var/test.db';
        if (is_file($dbPath)) {
            @unlink($dbPath);
        }

        self::bootKernel();
        $entityManager = self::getContainer()->get('doctrine')->getManager();

        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();

        if ($metadata) {
            $schemaTool->dropSchema($metadata);
            $schemaTool->createSchema($metadata);
        }

        self::ensureKernelShutdown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->entityManager = self::getContainer()->get('doctrine')->getManager();

        // The two-factor limiter keeps its count on disk in the tests, so that
        // it outlives the kernel reboot between two requests. Without this, a
        // test would start where the last one, or the last run, left off.
        self::getContainer()->get('two_factor_rate_limiter_pool')->clear();
    }

    protected function createAccount(string $email, string $password, string $name = 'Test User'): User
    {
        $user = new User();
        $user
            ->setEmail($email)
            ->setName($name)
        ;

        $passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($passwordHasher->hashPassword($user, $password));

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    /**
     * The tests of one class share a database, and DMARCo creates its account
     * only on an installation that has none yet.
     */
    protected function removeAccounts(): void
    {
        $this->entityManager->createQuery('DELETE FROM '.User::class)->execute();
        $this->entityManager->clear();
    }

    /**
     * Reports and domains belong to the whole installation, so a test that
     * counts them starts from none.
     */
    protected function removeReportData(): void
    {
        foreach ([ReportRecord::class, Report::class, Email::class, Domain::class, TlsReportPolicy::class, TlsReport::class, FailureReport::class] as $entityClass) {
            $this->entityManager->createQuery('DELETE FROM '.$entityClass)->execute();
        }
        $this->entityManager->clear();
    }

    protected function authorizeHeaders(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    protected function login(string $email, string $password): string
    {
        $payload = $this->loginPayload($email, $password);
        self::assertArrayHasKey('token', $payload);

        return $payload['token'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function loginPayload(string $email, string $password): array
    {
        $initialResponse = $this->requestJson(
            method: 'POST',
            uri: '/v1/auth/login_check',
            payload: [
                'username' => $email,
                'password' => $password,
            ],
        );

        $initialPayload = json_decode((string) $initialResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);
        if (200 === $initialResponse->getStatusCode()) {
            return $initialPayload;
        }

        self::assertSame(401, $initialResponse->getStatusCode(), (string) $initialResponse->getContent());
        self::assertSame('two_factor_required', $initialPayload['error'] ?? null);

        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user);

        $code = self::getContainer()->get(TwoFactorService::class)->getAppCode($user);

        $response = $this->requestJson(
            method: 'POST',
            uri: '/v1/auth/login_check',
            payload: [
                'username' => $email,
                'password' => $password,
                'two_factor_code' => $code,
            ],
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
