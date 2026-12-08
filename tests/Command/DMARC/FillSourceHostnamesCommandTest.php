<?php

declare(strict_types=1);

namespace App\Tests\Command\DMARC;

use App\Command\DMARC\Report\FillSourceHostnamesCommand;
use App\Entity\DMARC\Report;
use App\Entity\DMARC\ReportRecord;
use App\Entity\Email\Email;
use App\Entity\Platform\PlatformSettings;
use App\Message\DMARC\ProcessReport;
use App\MessageHandler\DMARC\ProcessReportHandler;
use App\Repository\DMARC\ReportRecordRepository;
use App\Repository\DMARC\ReportRepository;
use App\Service\DMARC\ReportXMLProcessor;
use App\Service\IpLookup\IpLookupInterface;
use App\Service\IpLookup\SourceHostnameLookup;
use App\Tests\Api\ApiIntegrationTestCase;
use App\Tests\Support\PlatformSettingsTestFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversClass(FillSourceHostnamesCommand::class)]
final class FillSourceHostnamesCommandTest extends ApiIntegrationTestCase
{
    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->removeReportData();
    }

    public function testFillsInTheNameOfSourcesThatHaveNone(): void
    {
        $this->storeReport();

        $tester = new CommandTester($this->command(new PlatformSettings('reporttoken')));
        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('1 of 2 addresses', $tester->getDisplay());

        $named = $this->record('192.0.2.1')->getSourceIpInfo();
        self::assertSame('mx.example.net', $named?->getHostname());
        self::assertTrue($named->isHostnameVerified());
        self::assertNull($this->record('192.0.2.2')->getSourceIpInfo()?->getHostname());

        // Only the address still without a name is looked at again.
        $this->asked = [];
        $tester->execute([]);
        self::assertStringContainsString('0 of 1 addresses', $tester->getDisplay());
        self::assertNotContains('1.2.0.192.in-addr.arpa', $this->asked);
    }

    public function testAsksNothingWhileIpLookupIsOff(): void
    {
        $this->storeReport();

        $tester = new CommandTester($this->command(new PlatformSettings('reporttoken')->setIpLookupEnabled(false)));
        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame([], $this->asked);
        self::assertNull($this->record('192.0.2.1')->getSourceIpInfo()?->getHostname());
    }

    private function command(PlatformSettings $settings): FillSourceHostnamesCommand
    {
        $zone = [
            '1.2.0.192.in-addr.arpa' => [['target' => 'mx.example.net']],
            'mx.example.net' => [['ip' => '192.0.2.1']],
        ];

        return new FillSourceHostnamesCommand(
            self::getContainer()->get(Connection::class),
            new SourceHostnameLookup(new ArrayAdapter(), function (string $name) use ($zone): array {
                $this->asked[] = $name;

                return $zone[$name] ?? [];
            }),
            PlatformSettingsTestFactory::provider($settings),
        );
    }

    private function record(string $sourceIp): ReportRecord
    {
        $this->entityManager->clear();
        $record = self::getContainer()->get(ReportRecordRepository::class)->findOneBy(['sourceIp' => $sourceIp]);
        self::assertInstanceOf(ReportRecord::class, $record);

        return $record;
    }

    /**
     * A report processed before sources were named: its two records have an
     * owner but no name.
     */
    private function storeReport(): void
    {
        $email = new Email()
            ->setCreatedAt(new \DateTimeImmutable())
            ->setFromAddress('noreply-dmarc-support@google.com')
            ->setToAddress('inbound@example.com')
            ->setMessageId('<message@example.com>')
            ->setAttachmentFilename('report.xml')
            ->setAttachmentContentType('application/xml')
        ;
        $report = new Report()->setEmail($email)->setRawXML($this->xml());
        $email->setReport($report);
        $this->entityManager->persist($email);
        $this->entityManager->persist($report);
        $this->entityManager->flush();

        $ipLookup = $this->createStub(IpLookupInterface::class);
        $ipLookup->method('lookup')->willReturn([
            'name' => 'Example Org',
            'country' => 'HU',
            'email' => ['abuse' => null, 'tech' => null],
        ]);

        new ProcessReportHandler(
            self::getContainer()->get(ReportRepository::class),
            $this->entityManager,
            new ReportXMLProcessor(new NullLogger()),
            $ipLookup,
            new NullLogger(),
        )(new ProcessReport($report->getId()->toRfc4122()));
    }

    private function xml(): string
    {
        $record = static fn (string $ip): string => <<<XML
              <record>
                <row>
                  <source_ip>{$ip}</source_ip>
                  <count>1</count>
                  <policy_evaluated><disposition>none</disposition><dkim>pass</dkim><spf>pass</spf></policy_evaluated>
                </row>
                <identifiers><header_from>example.com</header_from></identifiers>
                <auth_results>
                  <dkim><domain>example.com</domain><result>pass</result></dkim>
                  <spf><domain>example.com</domain><result>pass</result></spf>
                </auth_results>
              </record>
            XML;

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <feedback>
              <report_metadata>
                <org_name>google.com</org_name>
                <email>noreply-dmarc-support@google.com</email>
                <report_id>fill-hostnames</report_id>
                <date_range><begin>1700000000</begin><end>1700086400</end></date_range>
              </report_metadata>
              <policy_published><domain>example.com</domain><adkim>r</adkim><aspf>r</aspf><p>none</p><pct>100</pct></policy_published>
            {$record('192.0.2.1')}
            {$record('192.0.2.2')}
            </feedback>
            XML;
    }
}
