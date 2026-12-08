<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\DMARC;

use App\Entity\DMARC\Domain;
use App\Enum\DMARC\Domain\ProtectionLevel;
use App\Message\DMARC\ProcessDomain;
use App\MessageHandler\DMARC\ProcessDomainHandler;
use App\MessageHandler\DMARC\TestDnsRecordStore;
use App\Repository\DMARC\DomainRepository;
use App\Repository\Platform\PlatformSettingsRepository;
use App\Entity\Notification\Notification;
use App\Enum\Notification\NotificationEvent;
use App\Service\Intake\IntakeAddresses;
use App\Service\Notification\NotificationFactory;
use App\Service\Notification\Notifier;
use App\Tests\Api\ApiIntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

require_once __DIR__.'/../../Support/DnsRecordStub.php';

/**
 * @internal
 */
#[CoversClass(ProcessDomainHandler::class)]
final class ProcessDomainHandlerTest extends ApiIntegrationTestCase
{
    public function testInvokeUpdatesDomainWhenDmarcRecordFound(): void
    {
        // The record names the report address of the settings.
        $settings = self::getContainer()->get(PlatformSettingsRepository::class)->get();
        $settings->setReportAddressDomain('reports.example.test')->setApiIntakeEnabled(true)->setWebhookEnabled(true);
        $this->entityManager->flush();
        $token = $settings->getReportAddressToken();

        $domain = new Domain('example.com');
        $this->entityManager->persist($domain);
        $this->entityManager->flush();

        TestDnsRecordStore::setRecords([
            [
                'txt' => sprintf('v=DMARC1; p=quarantine; rua=mailto:%s@reports.example.test', $token),
            ],
        ]);

        $handler = new ProcessDomainHandler(
            self::getContainer()->get(DomainRepository::class),
            $this->entityManager,
            self::getContainer()->get(IntakeAddresses::class),
            self::getContainer()->get(NotificationFactory::class),
            self::getContainer()->get(Notifier::class),
        );

        $handler(new ProcessDomain($domain->getId()->toRfc4122()));

        $this->entityManager->refresh($domain);

        self::assertNotNull($domain->getLastChecked());
        self::assertSame(sprintf('v=DMARC1; p=quarantine; rua=mailto:%s@reports.example.test', $token), $domain->getDmarcRecord());
        self::assertSame(ProtectionLevel::MODERATE, $domain->getProtectionLevel());
        self::assertTrue($domain->isConfiguredCorrectly());
    }

    public function testInvokeKeepsDmarcFieldsWhenNoRecordFound(): void
    {
        $domain = new Domain('example.net');
        $this->entityManager->persist($domain);
        $this->entityManager->flush();

        TestDnsRecordStore::setRecords([]);

        $handler = new ProcessDomainHandler(
            self::getContainer()->get(DomainRepository::class),
            $this->entityManager,
            self::getContainer()->get(IntakeAddresses::class),
            self::getContainer()->get(NotificationFactory::class),
            self::getContainer()->get(Notifier::class),
        );

        $handler(new ProcessDomain($domain->getId()->toRfc4122()));

        $this->entityManager->refresh($domain);

        self::assertNotNull($domain->getLastChecked());
        self::assertNull($domain->getDmarcRecord());
        self::assertNull($domain->getProtectionLevel());
        self::assertNull($domain->isConfiguredCorrectly());
    }

    public function testARemovedDmarcRecordIsNoLongerShown(): void
    {
        $domain = new Domain('removed.example')
            ->setDmarcRecord('v=DMARC1; p=reject')
            ->setProtectionLevel(ProtectionLevel::STRONG)
            ->setIsConfiguredCorrectly(true)
        ;
        $this->entityManager->persist($domain);
        $this->entityManager->flush();

        // The domain still has its zone, but no DMARC record.
        TestDnsRecordStore::setRecords([['host' => 'removed.example', 'type' => 'NS', 'target' => 'ns1.example']]);
        TestDnsRecordStore::setRecordsFor('_dmarc.removed.example', [['host' => '_dmarc.removed.example', 'type' => 'TXT', 'txt' => 'some other text']]);
        $this->handler()(new ProcessDomain($domain->getId()->toRfc4122()));
        $this->entityManager->refresh($domain);

        self::assertNull($domain->getDmarcRecord());
        self::assertNull($domain->getProtectionLevel());
        self::assertNull($domain->isConfiguredCorrectly());
    }

    public function testAFailedDmarcLookupKeepsTheLastRecord(): void
    {
        $domain = new Domain('kept.example')
            ->setDmarcRecord('v=DMARC1; p=reject')
            ->setProtectionLevel(ProtectionLevel::STRONG)
            ->setIsConfiguredCorrectly(true)
        ;
        $this->entityManager->persist($domain);
        $this->entityManager->flush();

        TestDnsRecordStore::setRecords([['host' => 'kept.example', 'type' => 'NS', 'target' => 'ns1.example']]);
        TestDnsRecordStore::setRecordsFor('_dmarc.kept.example', false);
        $this->handler()(new ProcessDomain($domain->getId()->toRfc4122()));
        $this->entityManager->refresh($domain);

        self::assertSame('v=DMARC1; p=reject', $domain->getDmarcRecord());
        self::assertSame(ProtectionLevel::STRONG, $domain->getProtectionLevel());
        self::assertTrue($domain->isConfiguredCorrectly());
    }

    public function testInvokeReturnsWhenDomainMissing(): void
    {
        TestDnsRecordStore::setRecords([]);

        $handler = new ProcessDomainHandler(
            self::getContainer()->get(DomainRepository::class),
            $this->entityManager,
            self::getContainer()->get(IntakeAddresses::class),
            self::getContainer()->get(NotificationFactory::class),
            self::getContainer()->get(Notifier::class),
        );

        $handler(new ProcessDomain('00000000-0000-0000-0000-000000000000'));

        self::assertTrue(true);
    }

    public function testADomainMissingFromDnsIsCountedAndFoundAgainResets(): void
    {
        $domain = new Domain('gone.example');
        $this->entityManager->persist($domain);
        $this->entityManager->flush();

        TestDnsRecordStore::setRecords([]);
        $this->handler()(new ProcessDomain($domain->getId()->toRfc4122()));
        $this->entityManager->refresh($domain);

        self::assertSame(1, $domain->getMissingCheckCount());
        self::assertNotNull($domain->getMissingSince());
        self::assertFalse($domain->isInactive());

        TestDnsRecordStore::setRecords([['host' => 'gone.example', 'type' => 'NS', 'target' => 'ns1.example']]);
        $this->handler()(new ProcessDomain($domain->getId()->toRfc4122()));
        $this->entityManager->refresh($domain);

        self::assertSame(0, $domain->getMissingCheckCount());
        self::assertNull($domain->getMissingSince());
    }

    public function testAFailedLookupIsNotCountedAsMissing(): void
    {
        $domain = new Domain('flaky.example');
        $this->entityManager->persist($domain);
        $this->entityManager->flush();

        TestDnsRecordStore::setRecords([]);
        TestDnsRecordStore::setRecordsFor('flaky.example', false);
        $this->handler()(new ProcessDomain($domain->getId()->toRfc4122()));
        $this->entityManager->refresh($domain);

        self::assertNotNull($domain->getLastChecked());
        self::assertSame(0, $domain->getMissingCheckCount());
        self::assertNull($domain->getMissingSince());
    }

    public function testTheThirdDailyMissMarksTheDomainInactive(): void
    {
        $domain = new Domain('expired.example');
        // Two earlier daily checks found it missing.
        $domain->recordMissingFromDns(new \DateTimeImmutable('-2 days'));
        $domain->recordMissingFromDns(new \DateTimeImmutable('-1 day'));
        $this->entityManager->persist($domain);
        $this->entityManager->flush();

        TestDnsRecordStore::setRecords([]);
        $this->handler()(new ProcessDomain($domain->getId()->toRfc4122()));
        $this->entityManager->refresh($domain);

        self::assertSame(3, $domain->getMissingCheckCount());
        self::assertTrue($domain->isInactive());
        self::assertSame(1, $this->countNotifications(NotificationEvent::DOMAIN_INACTIVE));

        // Another miss says nothing new.
        $this->handler()(new ProcessDomain($domain->getId()->toRfc4122()));
        self::assertSame(1, $this->countNotifications(NotificationEvent::DOMAIN_INACTIVE));

        // Back in DNS, it is active again.
        TestDnsRecordStore::setRecords([['host' => 'expired.example', 'type' => 'A', 'ip' => '192.0.2.1']]);
        $this->handler()(new ProcessDomain($domain->getId()->toRfc4122()));
        $this->entityManager->refresh($domain);

        self::assertFalse($domain->isInactive());
    }

    private function countNotifications(NotificationEvent $event): int
    {
        return $this->entityManager->getRepository(Notification::class)->count(['event' => $event]);
    }

    private function handler(): ProcessDomainHandler
    {
        return new ProcessDomainHandler(
            self::getContainer()->get(DomainRepository::class),
            $this->entityManager,
            self::getContainer()->get(IntakeAddresses::class),
            self::getContainer()->get(NotificationFactory::class),
            self::getContainer()->get(Notifier::class),
        );
    }
}
