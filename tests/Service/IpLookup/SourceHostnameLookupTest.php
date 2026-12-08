<?php

declare(strict_types=1);

namespace App\Tests\Service\IpLookup;

use App\Entity\DMARC\IpInfo;
use App\Service\IpLookup\DnsTimeBudget;
use App\Service\IpLookup\SendingServices;
use App\Service\IpLookup\SourceHostnameLookup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * @internal
 */
#[CoversClass(SourceHostnameLookup::class)]
#[CoversClass(SendingServices::class)]
#[CoversClass(DnsTimeBudget::class)]
#[CoversClass(IpInfo::class)]
final class SourceHostnameLookupTest extends TestCase
{
    /** @var list<array{string, int}> */
    private array $asked = [];

    public function testConfirmsANameThatResolvesBackToTheAddress(): void
    {
        $lookup = $this->lookup([
            '1.2.0.192.in-addr.arpa' => [['target' => 'mail-wr1-f41.google.com']],
            'mail-wr1-f41.google.com' => [['ip' => '192.0.2.1']],
        ]);

        self::assertSame([
            'hostname' => 'mail-wr1-f41.google.com',
            'hostnameVerified' => true,
            'service' => 'Google',
        ], $lookup->lookup('192.0.2.1'));
    }

    public function testDoesNotConfirmANameThatResolvesElsewhere(): void
    {
        // Anyone can point the reverse DNS of their own address at any name.
        $lookup = $this->lookup([
            '1.2.0.192.in-addr.arpa' => [['target' => 'mail-wr1-f41.google.com']],
            'mail-wr1-f41.google.com' => [['ip' => '198.51.100.7']],
        ]);

        self::assertSame([
            'hostname' => 'mail-wr1-f41.google.com',
            'hostnameVerified' => false,
            'service' => null,
        ], $lookup->lookup('192.0.2.1'));
    }

    public function testConfirmsAnIpv6Address(): void
    {
        $lookup = $this->lookup([
            'a.2.2.0.0.0.0.0.0.0.0.0.0.0.0.0.0.2.0.0.4.6.8.4.0.5.4.1.0.0.a.2.ip6.arpa' => [['target' => 'mail-ej1-x62a.google.com.']],
            'mail-ej1-x62a.google.com' => [['ipv6' => '2a00:1450:4864:20::22a']],
        ]);

        $result = $lookup->lookup('2a00:1450:4864:20::22a');

        self::assertSame('mail-ej1-x62a.google.com', $result['hostname']);
        self::assertTrue($result['hostnameVerified']);
        self::assertSame([DNS_PTR, DNS_AAAA], array_column($this->asked, 1));
    }

    public function testAnswersNothingForAnAddressWithoutAName(): void
    {
        self::assertSame([
            'hostname' => null,
            'hostnameVerified' => false,
            'service' => null,
        ], $this->lookup([])->lookup('192.0.2.1'));
    }

    public function testKeepsAnAnswerButNotAFailedLookup(): void
    {
        $failing = true;
        $cache = new ArrayAdapter();
        $lookup = new SourceHostnameLookup($cache, function (string $name, int $type) use (&$failing): array|false {
            $this->asked[] = [$name, $type];
            if ($failing) {
                return false;
            }

            return DNS_PTR === $type ? [['target' => 'mx.example.net']] : [['ip' => '192.0.2.1']];
        });

        self::assertNull($lookup->lookup('192.0.2.1')['hostname']);
        $failing = false;
        self::assertSame('mx.example.net', $lookup->lookup('192.0.2.1')['hostname']);
        self::assertSame('mx.example.net', $lookup->lookup('192.0.2.1')['hostname']);
        self::assertCount(3, $this->asked);
    }

    public function testStopsAskingOnceTheTimeForDnsIsSpent(): void
    {
        $now = 0.0;
        $budget = new DnsTimeBudget(static function () use (&$now): float {
            return $now;
        });
        $lookup = new SourceHostnameLookup(new ArrayAdapter(), function (string $name, int $type) use (&$now): array {
            $this->asked[] = [$name, $type];
            $now += 4.0;

            return DNS_PTR === $type ? [['target' => 'mx.example.net']] : [['ip' => '192.0.2.1']];
        }, $budget);

        $budget->start(5.0);
        self::assertSame('mx.example.net', $lookup->lookup('192.0.2.1')['hostname']);
        self::assertNull($lookup->lookup('192.0.2.2')['hostname']);
        self::assertCount(2, $this->asked);

        // An address left without a name is asked for again next time.
        $budget->reset();
        self::assertSame('mx.example.net', $lookup->lookup('192.0.2.2')['hostname']);
        self::assertCount(4, $this->asked);
    }

    public function testIgnoresANameThatIsNotAHostname(): void
    {
        $lookup = $this->lookup([
            '1.2.0.192.in-addr.arpa' => [['target' => '<script>.example.com']],
        ]);

        self::assertNull($lookup->lookup('192.0.2.1')['hostname']);
    }

    public function testRefusesAnInvalidAddress(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->lookup([])->lookup('not-an-ip');
    }

    public function testKnowsAServiceByTheLongestDomainItsNameEndsIn(): void
    {
        self::assertSame('Microsoft', SendingServices::byHostname('mail-db8eur05on2101.outbound.protection.outlook.com'));
        self::assertSame('Mailchimp', SendingServices::byHostname('mail123.atl121.mcsv.net.'));
        self::assertNull(SendingServices::byHostname('google.com.example.net'));
        self::assertNull(SendingServices::byHostname('notgoogle.com'));
    }

    /**
     * Names the services' outgoing servers had in reverse DNS, forward-confirmed,
     * when the list was checked on 2026-12-08.
     */
    public function testKnowsTheNamesTheServicesSendFrom(): void
    {
        foreach ([
            'mta-out5.pod25.apne1.zdsys.com' => 'Zendesk',
            'shared-p200-i39.d.sender-sib.com' => 'Brevo',
            'shared-p100-i89.d.sp1-brevo.net' => 'Brevo',
            'ae.d.mailin.fr' => 'Brevo',
            'mail5.exim.smtpcorp.com' => 'SMTP2GO',
            'mail-0701.mail-europe.com' => 'Proton Mail',
            'ct-ua11p00im-quki07173001.ua.silu.net' => 'Apple iCloud',
            'qs51p00im-qukt01071502.me.com' => 'Apple iCloud',
            'sender4-1.zohomail.com' => 'Zoho Mail',
            'mta-174-80-5.sparkpostmail.com' => 'SparkPost',
            'mx0a-00174802.pphosted.com' => 'Proofpoint',
            'cr5.mta.exacttarget.com' => 'Salesforce Marketing Cloud',
            'mail136-8.atl41.mandrillapp.com' => 'Mailchimp Transactional',
            'mail-wm1-f31.google.com' => 'Google',
        ] as $hostname => $service) {
            self::assertSame($service, SendingServices::byHostname($hostname), $hostname);
        }
    }

    public function testAStoredRecordShowsTheServiceOfItsConfirmedNameByTheCurrentList(): void
    {
        $info = new IpInfo()->setHostname('mta-out5.pod25.apne1.zdsys.com')->setHostnameVerified(true)->setService(null);
        self::assertSame('Zendesk', $info->getService());

        $info->setHostnameVerified(false);
        self::assertNull($info->getService());
    }

    /**
     * @param array<string, list<array<string, string>>> $zone
     */
    private function lookup(array $zone): SourceHostnameLookup
    {
        return new SourceHostnameLookup(new ArrayAdapter(), function (string $name, int $type) use ($zone): array {
            $this->asked[] = [$name, $type];

            return $zone[$name] ?? [];
        });
    }
}
