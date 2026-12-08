<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\DMARC;

use App\Entity\DMARC\Report;
use App\Entity\DMARC\ReportRecord;
use App\Entity\Email\Email;
use App\Enum\DMARC\DispositionType;
use App\Enum\DMARC\SPFResult;
use App\Message\DMARC\ProcessReport;
use App\MessageHandler\DMARC\ProcessReportHandler;
use App\Repository\DMARC\ReportRecordRepository;
use App\Repository\DMARC\ReportRepository;
use App\Service\DMARC\ReportXMLProcessor;
use App\Service\IpLookup\IpLookupInterface;
use App\Tests\Api\ApiIntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Uid\Uuid;

/**
 * @internal
 */
#[CoversClass(ProcessReportHandler::class)]
final class ProcessReportHandlerTest extends ApiIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->removeReportData();
    }

    public function testInvokePopulatesReportAndRecords(): void
    {
        $email = new Email();
        $email
            ->setCreatedAt(new \DateTimeImmutable())
            ->setFromAddress('noreply-dmarc-support@google.com')
            ->setToAddress('inbound@example.com')
            ->setMessageId('<message@example.com>')
            ->setAttachmentFilename('report.xml')
            ->setAttachmentContentType('application/xml')
        ;

        $report = new Report();
        $report
            ->setEmail($email)
            ->setRawXML($this->validXml())
        ;
        $email->setReport($report);

        $this->entityManager->persist($email);
        $this->entityManager->persist($report);
        $this->entityManager->flush();

        $ipLookup = $this->createStub(IpLookupInterface::class);
        $ipLookup->method('lookup')->willReturn([
            'name' => 'Example Org',
            'country' => 'HU',
            'email' => [
                'abuse' => 'abuse@example.com',
                'tech' => 'tech@example.com',
            ],
            'hostname' => 'a8-1.smtp-out.amazonses.com',
            'hostnameVerified' => true,
            'service' => 'Amazon SES',
        ]);

        $handler = new ProcessReportHandler(
            self::getContainer()->get(ReportRepository::class),
            $this->entityManager,
            new ReportXMLProcessor(new NullLogger()),
            $ipLookup,
            $this->createStub(LoggerInterface::class)
        );

        $handler(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);

        self::assertTrue($report->isProcessed());
        self::assertSame('google.com', $report->getReportingOrganization());
        self::assertSame('noreply-dmarc-support@google.com', $report->getReportingOrganizationEmail());
        self::assertSame('example.com', $report->getDomain());
        self::assertSame(1, $report->getSumCount());
        self::assertSame(1.0, $report->getDmarcCompliance());
        self::assertSame(1.0, $report->getSpfCompliance());
        self::assertSame(1.0, $report->getDkimCompliance());
        self::assertTrue($report->isVerified());

        $recordRepository = self::getContainer()->get(ReportRecordRepository::class);
        $records = $recordRepository->findBy(['report' => $report]);

        self::assertCount(1, $records);

        $record = $records[0];
        self::assertInstanceOf(ReportRecord::class, $record);
        self::assertSame('192.0.2.1', $record->getSourceIp());
        self::assertSame('pass', $record->getDkimAuth());
        self::assertSame('example.com', $record->getDkimDomain());
        self::assertSame('selector', $record->getDkimSelector());
        self::assertSame('example.com', $record->getSpfDomain());
        self::assertSame('Example Org', $record->getSourceIpInfo()?->getOrgName());
        self::assertSame('HU', $record->getSourceIpInfo()?->getOrgCountry());
        self::assertSame('a8-1.smtp-out.amazonses.com', $record->getSourceIpInfo()?->getHostname());
        self::assertTrue($record->getSourceIpInfo()?->isHostnameVerified());
        self::assertSame('Amazon SES', $record->getSourceIpInfo()?->getService());
    }

    public function testInvokeDropsACopyStoredBeforeCopiesWereRecognized(): void
    {
        // Two copies an earlier version stored, neither of them processed yet.
        $first = $this->createReportWithXml($this->validXml());
        $copy = $this->createReportWithXml($this->validXml());
        $copyId = $copy->getId();
        self::assertNotNull($copyId);

        $handler = new ProcessReportHandler(
            self::getContainer()->get(ReportRepository::class),
            $this->entityManager,
            new ReportXMLProcessor(new NullLogger()),
            $this->createStub(IpLookupInterface::class),
            $this->createStub(LoggerInterface::class),
        );

        $handler(new ProcessReport($first->getId()->toRfc4122()));
        $handler(new ProcessReport($copyId->toRfc4122()));

        $this->entityManager->clear();
        $reports = self::getContainer()->get(ReportRepository::class)->findAll();
        self::assertCount(1, $reports);
        self::assertTrue($reports[0]->isProcessed());
        self::assertNull(self::getContainer()->get(ReportRepository::class)->find($copyId));
    }

    public function testInvokeReturnsWhenReportMissing(): void
    {
        $handler = new ProcessReportHandler(
            self::getContainer()->get(ReportRepository::class),
            $this->entityManager,
            new ReportXMLProcessor(new NullLogger()),
            $this->createStub(IpLookupInterface::class),
            $this->createStub(LoggerInterface::class)
        );

        $handler(new ProcessReport(Uuid::v4()->toRfc4122()));

        self::assertTrue(true);
    }

    public function testInvokeReturnsWhenReportAlreadyProcessed(): void
    {
        $report = $this->createReportWithXml($this->validXml());
        $report->setIsProcessed(true);
        $this->entityManager->flush();

        $handler = new ProcessReportHandler(
            self::getContainer()->get(ReportRepository::class),
            $this->entityManager,
            new ReportXMLProcessor(new NullLogger()),
            $this->createStub(IpLookupInterface::class),
            $this->createStub(LoggerInterface::class)
        );

        $handler(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);
        self::assertTrue($report->isProcessed());
    }

    public function testInvokeThrowsWhenXmlEmpty(): void
    {
        $report = $this->createReportWithXml('');

        $handler = new ProcessReportHandler(
            self::getContainer()->get(ReportRepository::class),
            $this->entityManager,
            new ReportXMLProcessor(new NullLogger()),
            $this->createStub(IpLookupInterface::class),
            $this->createStub(LoggerInterface::class)
        );

        $this->expectException(\LogicException::class);

        $handler(new ProcessReport($report->getId()->toRfc4122()));
    }

    public function testInvokeThrowsWhenDeserializeFails(): void
    {
        $report = $this->createReportWithXml('<feedback>');

        $handler = new ProcessReportHandler(
            self::getContainer()->get(ReportRepository::class),
            $this->entityManager,
            new ReportXMLProcessor(new NullLogger()),
            $this->createStub(IpLookupInterface::class),
            $this->createStub(LoggerInterface::class)
        );

        $this->expectException(UnrecoverableMessageHandlingException::class);

        $handler(new ProcessReport($report->getId()->toRfc4122()));
    }

    public function testInvokeLogsWhenIpLookupFails(): void
    {
        $report = $this->createReportWithXml($this->validXml('203.0.113.10'));

        $ipLookup = $this->createStub(IpLookupInterface::class);
        $ipLookup->method('lookup')->willThrowException(new \InvalidArgumentException('bad ip'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects(self::once())
            ->method('error')
            ->with('Failed to lookup IP address.', self::arrayHasKey('ip'))
        ;

        $handler = new ProcessReportHandler(
            self::getContainer()->get(ReportRepository::class),
            $this->entityManager,
            new ReportXMLProcessor(new NullLogger()),
            $ipLookup,
            $logger
        );

        $handler(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);
        self::assertTrue($report->isProcessed());
        self::assertFalse($report->getRecords()->isEmpty());
    }

    public function testInvokeMarksReportAsNotVerifiedWhenSenderDoesNotMatch(): void
    {
        $email = new Email();
        $email
            ->setCreatedAt(new \DateTimeImmutable())
            ->setFromAddress('other@example.com')
            ->setToAddress('inbound@example.com')
            ->setMessageId('<message-mismatch@example.com>')
            ->setAttachmentFilename('report.xml')
            ->setAttachmentContentType('application/xml')
        ;

        $report = new Report();
        $report
            ->setEmail($email)
            ->setRawXML($this->validXml())
        ;
        $email->setReport($report);

        $this->entityManager->persist($email);
        $this->entityManager->persist($report);
        $this->entityManager->flush();

        $handler = new ProcessReportHandler(
            self::getContainer()->get(ReportRepository::class),
            $this->entityManager,
            new ReportXMLProcessor(new NullLogger()),
            $this->createStub(IpLookupInterface::class),
            $this->createStub(LoggerInterface::class)
        );

        $handler(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);

        self::assertFalse($report->isVerified());
    }

    public function testInvokeMarksKnownSenderOrganizationPairsAsVerified(): void
    {
        $report = $this->createReportWithXml(
            $this->validXmlForReporter('Enterprise Outlook', 'dmarcreport@microsoft.com')
        );

        $email = $report->getEmail();
        self::assertInstanceOf(Email::class, $email);
        $email->setFromAddress('dmarcreport@microsoft.com');
        $this->entityManager->flush();

        $handler = new ProcessReportHandler(
            self::getContainer()->get(ReportRepository::class),
            $this->entityManager,
            new ReportXMLProcessor(new NullLogger()),
            $this->createStub(IpLookupInterface::class),
            $this->createStub(LoggerInterface::class)
        );

        $handler(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);

        self::assertTrue($report->isVerified());
    }

    public function testInvokeProcessesRfc9990ReportWithoutSpfResult(): void
    {
        $report = $this->createReportWithXml($this->rfc9990Xml(<<<'XML'
<dkim>
  <domain>example.com</domain>
  <selector>selector</selector>
  <result>pass</result>
</dkim>
XML));

        $this->rfc9990Handler()(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);

        self::assertTrue($report->isProcessed());
        self::assertSame('https://support.google.com/a/answer/2466580', $report->getReportingOrganizationExtraContact());
        self::assertNull($report->getPctPolicy());
        self::assertNull($report->getAdkimPolicy());
        self::assertSame(3, $report->getSumCount());

        $records = self::getContainer()->get(ReportRecordRepository::class)->findBy(['report' => $report]);

        self::assertCount(1, $records);
        self::assertInstanceOf(ReportRecord::class, $records[0]);
        self::assertSame('selector', $records[0]->getDkimSelector());
        self::assertSame('', $records[0]->getSpfDomain());
        self::assertSame(SPFResult::UNKNOWN, $records[0]->getSpfAuth());
    }

    public function testInvokeStoresRfc9990PassDispositionAsDelivered(): void
    {
        $report = $this->createReportWithXml($this->rfc9990Xml(<<<'XML'
<dkim>
  <domain>example.com</domain>
  <selector>selector</selector>
  <result>pass</result>
</dkim>
XML));

        $this->rfc9990Handler()(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);

        $records = self::getContainer()->get(ReportRecordRepository::class)->findBy(['report' => $report]);

        self::assertCount(1, $records);
        self::assertSame(DispositionType::NONE, $records[0]->getDisposition());
        self::assertSame(1.0, $report->getDmarcCompliance());
    }

    public function testInvokeStoresRfc9990SpfPolicyResult(): void
    {
        $report = $this->createReportWithXml($this->rfc9990Xml(<<<'XML'
<dkim>
  <domain>example.com</domain>
  <selector>selector</selector>
  <result>pass</result>
</dkim>
<spf>
  <domain>example.com</domain>
  <result>policy</result>
</spf>
XML));

        $this->rfc9990Handler()(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);

        self::assertTrue($report->isProcessed());

        $records = self::getContainer()->get(ReportRecordRepository::class)->findBy(['report' => $report]);

        self::assertCount(1, $records);
        self::assertSame(SPFResult::POLICY, $records[0]->getSpfAuth());
        self::assertSame('example.com', $records[0]->getSpfDomain());
    }

    public function testInvokeTakesTheEnvelopeSendersSpfResultWhateverTheOrder(): void
    {
        $report = $this->createReportWithXml($this->rfc9990Xml(<<<'XML'
<dkim>
  <domain>example.com</domain>
  <selector>selector</selector>
  <result>pass</result>
</dkim>
<spf>
  <domain>mx.example.net</domain>
  <scope>helo</scope>
  <result>pass</result>
</spf>
<spf>
  <domain>bounces.example.com</domain>
  <scope>mfrom</scope>
  <result>softfail</result>
</spf>
XML));

        $this->rfc9990Handler()(new ProcessReport($report->getId()->toRfc4122()));

        $records = self::getContainer()->get(ReportRecordRepository::class)->findBy(['report' => $report]);

        self::assertCount(1, $records);
        self::assertSame(SPFResult::SOFTFAIL, $records[0]->getSpfAuth());
        self::assertSame('mx.example.net/bounces.example.com', $records[0]->getSpfDomain());
    }

    public function testInvokeKeepsTheRfc9990FieldsAndTheHumanResults(): void
    {
        $xml = str_replace(
            ['<np>reject</np>', '</date_range>', '<header_from>example.com</header_from>'],
            ['<np>reject</np><testing>y</testing><discovery_method>psl</discovery_method><fo>1</fo>', '</date_range><generator>Reporter 2.0</generator><error>Late data</error>', '<header_from>example.com</header_from><envelope_to>receiver.example</envelope_to>'],
            $this->rfc9990Xml(<<<'XML'
<dkim>
  <domain>example.com</domain>
  <selector>selector</selector>
  <result>pass</result>
  <human_result>good signature</human_result>
</dkim>
<spf>
  <domain>bounces.example.com</domain>
  <scope>mfrom</scope>
  <result>fail</result>
</spf>
XML),
        );
        $report = $this->createReportWithXml($xml);

        $this->rfc9990Handler()(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);
        self::assertSame('y', $report->getTestingPolicy());
        self::assertSame('psl', $report->getDiscoveryMethod());
        self::assertSame('1', $report->getFoPolicy());
        self::assertSame('Reporter 2.0', $report->getGenerator());
        self::assertSame(['Late data'], $report->getReportErrors());

        $records = self::getContainer()->get(ReportRecordRepository::class)->findBy(['report' => $report]);
        self::assertCount(1, $records);
        self::assertSame('receiver.example', $records[0]->getEnvelopeTo());
        self::assertSame([['method' => 'dkim', 'domain' => 'example.com', 'text' => 'good signature']], $records[0]->getHumanResults());
    }

    public function testInvokeFillsTheEnvelopeSenderFromItsSpfResult(): void
    {
        $report = $this->createReportWithXml($this->rfc9990Xml(<<<'XML'
<spf>
  <domain>mx.example.net</domain>
  <scope>helo</scope>
  <result>pass</result>
</spf>
<spf>
  <domain>Bounces.Example.com</domain>
  <scope>mfrom</scope>
  <result>fail</result>
</spf>
XML));

        $this->rfc9990Handler()(new ProcessReport($report->getId()->toRfc4122()));

        $records = self::getContainer()->get(ReportRecordRepository::class)->findBy(['report' => $report]);
        self::assertCount(1, $records);
        // No <envelope_from>: the envelope sender's SPF result names its domain.
        self::assertSame('bounces.example.com', $records[0]->getEnvelopeFrom());
    }

    public function testInvokeDoesNotTakeAHeloResultForTheEnvelopeSender(): void
    {
        $report = $this->createReportWithXml($this->rfc9990Xml(<<<'XML'
<spf>
  <domain>mx.example.net</domain>
  <scope>helo</scope>
  <result>pass</result>
</spf>
XML));

        $this->rfc9990Handler()(new ProcessReport($report->getId()->toRfc4122()));

        $records = self::getContainer()->get(ReportRecordRepository::class)->findBy(['report' => $report]);
        self::assertCount(1, $records);
        self::assertNull($records[0]->getEnvelopeFrom());
    }

    public function testInvokeCutsManyDkimSignaturesToTheirColumns(): void
    {
        $signatures = '';
        for ($i = 1; $i <= 12; ++$i) {
            $signatures .= sprintf(
                "<dkim><domain>signer-number-%02d.mailing-list.example.org</domain><selector>selector-%02d-2026</selector><result>pass</result></dkim>\n",
                $i,
                $i,
            );
        }
        $report = $this->createReportWithXml($this->rfc9990Xml($signatures));

        $this->rfc9990Handler()(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);
        self::assertTrue($report->isProcessed());

        $records = self::getContainer()->get(ReportRecordRepository::class)->findBy(['report' => $report]);

        self::assertCount(1, $records);
        self::assertSame(255, mb_strlen((string) $records[0]->getDkimDomain()));
        self::assertStringStartsWith('signer-number-01.mailing-list.example.org/', (string) $records[0]->getDkimDomain());
        self::assertLessThanOrEqual(255, mb_strlen((string) $records[0]->getDkimSelector()));
        self::assertLessThanOrEqual(255, mb_strlen((string) $records[0]->getDkimAuth()));
    }

    public function testInvokeCountsComplianceByMessagesAndAlignmentNotDisposition(): void
    {
        $record = static fn (string $ip, int $count, string $dkim, string $spf): string => <<<XML
  <record>
    <row>
      <source_ip>{$ip}</source_ip>
      <count>{$count}</count>
      <policy_evaluated>
        <disposition>none</disposition>
        <dkim>{$dkim}</dkim>
        <spf>{$spf}</spf>
      </policy_evaluated>
    </row>
    <identifiers>
      <header_from>example.com</header_from>
    </identifiers>
    <auth_results>
      <spf>
        <domain>example.com</domain>
        <result>pass</result>
      </spf>
    </auth_results>
  </record>
XML;

        // Under p=none every message is delivered, failing ones included.
        $xml = (string) preg_replace(
            '#<record>.*</record>#s',
            $record('192.0.2.1', 6, 'pass', 'fail')
            .$record('192.0.2.2', 3, 'fail', 'pass')
            .$record('192.0.2.3', 1, 'fail', 'fail'),
            $this->validXml(),
        );

        $report = $this->createReportWithXml($xml);

        $this->rfc9990Handler()(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);

        self::assertSame(10, $report->getSumCount());
        self::assertSame(0.9, $report->getDmarcCompliance());
        self::assertSame(0.6, $report->getDkimCompliance());
        self::assertSame(0.3, $report->getSpfCompliance());
    }

    public function testInvokeKeepsTheSendersDomainsAndWhyThePolicyWasOverridden(): void
    {
        $xml = str_replace(
            ['<spf>pass</spf>
      </policy_evaluated>', '<header_from>example.com</header_from>'],
            ['<spf>pass</spf>
        <reason><type>forwarded</type></reason>
        <reason><type>local_policy</type><comment>arrived through a list</comment></reason>
      </policy_evaluated>', '<header_from>News.Example.com</header_from><envelope_from>bounces.example.net</envelope_from>'],
            $this->validXml(),
        );
        $report = $this->createReportWithXml($xml);

        $this->rfc9990Handler()(new ProcessReport($report->getId()->toRfc4122()));

        $records = self::getContainer()->get(ReportRecordRepository::class)->findBy(['report' => $report]);
        self::assertCount(1, $records);
        self::assertSame('news.example.com', $records[0]->getHeaderFrom());
        self::assertSame('bounces.example.net', $records[0]->getEnvelopeFrom());
        self::assertSame(
            [['type' => 'forwarded', 'comment' => null], ['type' => 'local_policy', 'comment' => 'arrived through a list']],
            $records[0]->getOverrideReasons(),
        );
    }

    public function testInvokeLeavesComplianceEmptyWhenTheReportCountsNoMessages(): void
    {
        $report = $this->createReportWithXml(str_replace('<count>1</count>', '<count>0</count>', $this->validXml()));

        $this->rfc9990Handler()(new ProcessReport($report->getId()->toRfc4122()));

        $this->entityManager->refresh($report);

        self::assertTrue($report->isProcessed());
        self::assertSame(0, $report->getSumCount());
        self::assertNull($report->getDmarcCompliance());
    }

    private function rfc9990Handler(): ProcessReportHandler
    {
        return new ProcessReportHandler(
            self::getContainer()->get(ReportRepository::class),
            $this->entityManager,
            new ReportXMLProcessor(new NullLogger()),
            $this->createStub(IpLookupInterface::class),
            $this->createStub(LoggerInterface::class)
        );
    }

    private function rfc9990Xml(string $authResults): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feedback xmlns="urn:ietf:params:xml:ns:dmarc-2.0">
  <version>1.0</version>
  <report_metadata>
    <org_name>google.com</org_name>
    <email>noreply-dmarc-support@google.com</email>
    <extra_contact_info lang="en">https://support.google.com/a/answer/2466580</extra_contact_info>
    <report_id>rfc9990-report</report_id>
    <date_range>
      <begin>1700000000</begin>
      <end>1700086400</end>
    </date_range>
  </report_metadata>
  <policy_published>
    <domain>example.com</domain>
    <p>reject</p>
    <np>reject</np>
  </policy_published>
  <record>
    <row>
      <source_ip>192.0.2.1</source_ip>
      <count>3</count>
      <policy_evaluated>
        <disposition>pass</disposition>
        <dkim>pass</dkim>
        <spf>fail</spf>
      </policy_evaluated>
    </row>
    <identifiers>
      <header_from>example.com</header_from>
    </identifiers>
    <auth_results>
{$authResults}
    </auth_results>
  </record>
</feedback>
XML;
    }

    private function createReportWithXml(string $xml): Report
    {
        $email = new Email();
        $email
            ->setCreatedAt(new \DateTimeImmutable())
            ->setFromAddress('noreply-dmarc-support@google.com')
            ->setToAddress('inbound@example.com')
            ->setMessageId('<message@example.com>')
            ->setAttachmentFilename('report.xml')
            ->setAttachmentContentType('application/xml')
        ;

        $report = new Report();
        $report
            ->setEmail($email)
            ->setRawXML($xml)
        ;
        $email->setReport($report);

        $this->entityManager->persist($email);
        $this->entityManager->persist($report);
        $this->entityManager->flush();

        return $report;
    }

    private function validXml(string $sourceIp = '192.0.2.1'): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feedback>
  <report_metadata>
    <org_name>google.com</org_name>
    <email>noreply-dmarc-support@google.com</email>
    <report_id>test-report</report_id>
    <date_range>
      <begin>1700000000</begin>
      <end>1700086400</end>
    </date_range>
  </report_metadata>
  <policy_published>
    <domain>example.com</domain>
    <adkim>r</adkim>
    <aspf>r</aspf>
    <p>none</p>
    <sp>none</sp>
    <pct>100</pct>
  </policy_published>
  <record>
    <row>
      <source_ip>{$sourceIp}</source_ip>
      <count>1</count>
      <policy_evaluated>
        <disposition>none</disposition>
        <dkim>pass</dkim>
        <spf>pass</spf>
      </policy_evaluated>
    </row>
    <identifiers>
      <header_from>example.com</header_from>
    </identifiers>
    <auth_results>
      <dkim>
        <domain>example.com</domain>
        <selector>selector</selector>
        <result>pass</result>
      </dkim>
      <spf>
        <domain>example.com</domain>
        <result>pass</result>
      </spf>
    </auth_results>
  </record>
</feedback>
XML;
    }

    private function validXmlForReporter(string $orgName, string $email): string
    {
        return str_replace(
            ['<org_name>google.com</org_name>', '<email>noreply-dmarc-support@google.com</email>'],
            [sprintf('<org_name>%s</org_name>', $orgName), sprintf('<email>%s</email>', $email)],
            $this->validXml(),
        );
    }
}
