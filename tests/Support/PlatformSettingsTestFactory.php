<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Platform\PlatformSettings;
use App\Entity\Intake\Mailbox;
use App\Repository\DMARC\FailureReportRepository;
use App\Repository\Intake\MailboxRepository;
use App\Repository\Platform\PlatformSettingsRepository;
use App\Repository\TLS\TlsReportRepository;
use App\Service\Email\AggregateReportPostboxAddressProvider;
use App\Service\Intake\IntakeAddresses;
use App\Service\Intake\IntakeStatus;
use App\Service\Release\ReleaseChecker;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use App\Service\Platform\LegacyEnvironment;
use App\Service\Platform\PlatformSettingsProvider;
use App\Service\Security\SecretBox;
use PHPUnit\Framework\TestCase;

/**
 * Builds the settings provider over one in-memory row of settings, for the
 * tests of the services that read it.
 */
final class PlatformSettingsTestFactory
{
    public const string KEY = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    /**
     * @param array<string, string> $environment
     */
    public static function provider(
        ?PlatformSettings $settings = null,
        ?string $key = self::KEY,
        array $environment = [],
    ): PlatformSettingsProvider {
        // TestCase::createStub() is static but protected.
        $repository = new \ReflectionMethod(TestCase::class, 'createStub')->invoke(null, PlatformSettingsRepository::class);
        assert($repository instanceof PlatformSettingsRepository);
        $repository->method('get')->willReturn($settings ?? new PlatformSettings('reporttoken'));

        return new PlatformSettingsProvider($repository, new SecretBox($key), new LegacyEnvironment($environment), 'https://dmarc.example.test');
    }

    /**
     * The intake addresses: the gateway's, from these settings, and those of
     * the given mailboxes.
     *
     * @param list<Mailbox> $mailboxes
     */
    public static function intakeAddresses(?PlatformSettings $settings = null, array $mailboxes = []): IntakeAddresses
    {
        $provider = self::provider($settings);
        $repository = new \ReflectionMethod(TestCase::class, 'createStub')->invoke(null, MailboxRepository::class);
        assert($repository instanceof MailboxRepository);
        $repository->method('findEnabled')->willReturn($mailboxes);

        return new IntakeAddresses($provider, new AggregateReportPostboxAddressProvider($provider), $repository);
    }

    /**
     * Settings under which the gateway address is a report address.
     */
    public static function gatewaySettings(string $token, string $domain): PlatformSettings
    {
        return new PlatformSettings($token)->setReportAddressDomain($domain)->setApiIntakeEnabled(true)->setWebhookEnabled(true);
    }

    /**
     * The intake status over the given mailboxes, enabled or not.
     *
     * @param list<Mailbox> $mailboxes
     */
    public static function intakeStatus(array $mailboxes = []): IntakeStatus
    {
        $stub = new \ReflectionMethod(TestCase::class, 'createStub');
        $repository = $stub->invoke(null, MailboxRepository::class);
        assert($repository instanceof MailboxRepository);
        $repository->method('findAllByName')->willReturn($mailboxes);
        $entityManager = $stub->invoke(null, EntityManagerInterface::class);
        assert($entityManager instanceof EntityManagerInterface);
        $tls = $stub->invoke(null, TlsReportRepository::class);
        assert($tls instanceof TlsReportRepository);
        $failure = $stub->invoke(null, FailureReportRepository::class);
        assert($failure instanceof FailureReportRepository);

        return new IntakeStatus($entityManager, $tls, $failure, $repository);
    }

    /**
     * A release checker that runs the given version and, when latest is
     * given, has the update check on and finds that release on GitHub.
     */
    public static function releaseChecker(?string $latest = null, string $version = '0.10'): ReleaseChecker
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse((string) json_encode(['tag_name' => 'v'.$latest])));

        return new ReleaseChecker(
            $client,
            new ArrayAdapter(),
            self::provider(new PlatformSettings('reporttoken')->setUpdateCheckEnabled(null !== $latest)),
            new NullLogger(),
            $version,
        );
    }
}
