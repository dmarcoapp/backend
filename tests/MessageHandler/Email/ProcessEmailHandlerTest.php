<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler\Email;

use App\Entity\DMARC\Domain;
use App\Entity\DMARC\Report;
use App\Entity\Email\Email;
use App\Entity\User\BlocklistEntry;
use App\Message\DMARC\ProcessReport;
use App\Message\Email\ProcessEmail;
use App\MessageHandler\Email\ProcessEmailHandler;
use App\Repository\DMARC\DomainRepository;
use App\Repository\DMARC\ReportRepository;
use App\Repository\Email\EmailRepository;
use App\Service\DMARC\ReportXMLProcessor;
use App\Service\User\BlocklistMatcher;
use App\Tests\Api\ApiIntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @internal
 */
#[CoversClass(ProcessEmailHandler::class)]
final class ProcessEmailHandlerTest extends ApiIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->removeReportData();
    }

    public function testInvokeThrowsWhenEmailMissing(): void
    {
        $handler = $this->createHandler(
            self::getContainer()->get(EmailRepository::class),
            $this->createStub(MessageBusInterface::class),
            $this->createStub(LoggerInterface::class),
        );

        $this->expectException(UnrecoverableMessageHandlingException::class);

        $handler(new ProcessEmail(Uuid::v4()->toRfc4122()));
    }

    public function testInvokeDispatchesReportWhenXmlIsValidAndCreatesDomain(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $domainRepository = self::getContainer()->get(DomainRepository::class);
        $reportRepository = self::getContainer()->get(ReportRepository::class);
        $messageBus = $this->createMock(MessageBusInterface::class);

        $xmlContent = $this->validXml();
        $email = $this->createEmail('report.xml', $xmlContent);
        $emailRepository->save($email);

        $messageBus
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static function (ProcessReport $message): bool {
                return Uuid::isValid($message->reportId);
            }))
            ->willReturnCallback(static fn (ProcessReport $message): Envelope => new Envelope($message))
        ;

        $handler = $this->createHandler(
            $emailRepository,
            $messageBus,
            $this->createStub(LoggerInterface::class),
        );

        $handler(new ProcessEmail($email->getId()->toRfc4122()));

        $report = $reportRepository->findOneBy(['email' => $email]);
        self::assertNotNull($report);
        self::assertSame($xmlContent, $report->getRawXML());

        // The report holds the XML now, so the email does not keep a second copy.
        $this->entityManager->refresh($email);
        self::assertNull($email->getAttachmentContent());

        $domain = $domainRepository->findOneBy(['domain' => 'example.com']);
        self::assertInstanceOf(Domain::class, $domain);
        self::assertEquals(new \DateTimeImmutable('2024-01-01 10:00:00'), $domain->getLastReportAt());
    }

    public function testInvokeDropsAReportAboutABlocklistedDomain(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $this->entityManager->persist(new BlocklistEntry('example.com'));
        $this->entityManager->flush();

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects(self::never())->method('dispatch');
        $handler = $this->createHandler($emailRepository, $messageBus, $this->createStub(LoggerInterface::class));

        $email = $this->createEmail('report.xml', $this->validXml());
        $emailRepository->save($email);
        $emailId = $email->getId();
        $handler(new ProcessEmail($emailId->toRfc4122()));

        $this->entityManager->clear();
        self::assertNull($emailRepository->find($emailId));
        self::assertNull(self::getContainer()->get(DomainRepository::class)->findOneBy(['domain' => 'example.com']));
        self::assertSame(0, self::getContainer()->get(ReportRepository::class)->count([]));

        $this->entityManager->createQuery('DELETE FROM '.BlocklistEntry::class)->execute();
    }

    public function testInvokeMovesTheLastReportTimeOfADomainForwardOnly(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);

        $domain = new Domain('example.com');
        $domain->setLastReportAt(new \DateTimeImmutable('2023-12-31 08:00:00'));
        $this->entityManager->persist($domain);
        $this->entityManager->flush();

        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus
            ->method('dispatch')
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message))
        ;
        $handler = $this->createHandler($emailRepository, $messageBus, $this->createStub(LoggerInterface::class));

        $email = $this->createEmail('report.xml', $this->validXml());
        $emailRepository->save($email);
        $handler(new ProcessEmail($email->getId()->toRfc4122()));

        $this->entityManager->refresh($domain);
        self::assertEquals(new \DateTimeImmutable('2024-01-01 10:00:00'), $domain->getLastReportAt());

        // A report that reached DMARCo earlier, processed only now, leaves the time alone.
        $older = $this->createEmail('report.xml', $this->validXml('198.51.100.7', 'example.com', 'report-older'));
        $older->setCreatedAt(new \DateTimeImmutable('2023-12-30 08:00:00'));
        $emailRepository->save($older);
        $handler(new ProcessEmail($older->getId()->toRfc4122()));

        $this->entityManager->refresh($domain);
        self::assertEquals(new \DateTimeImmutable('2024-01-01 10:00:00'), $domain->getLastReportAt());
    }

    public function testInvokeKeepsOneDomainWhateverCaseAReportWritesItIn(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $domainRepository = self::getContainer()->get(DomainRepository::class);

        // Stored before reports were lower-cased.
        $domain = new Domain('Example.com');
        $this->entityManager->persist($domain);
        $this->entityManager->flush();

        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus
            ->method('dispatch')
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message))
        ;
        $handler = $this->createHandler($emailRepository, $messageBus, $this->createStub(LoggerInterface::class));

        $email = $this->createEmail('report.xml', $this->validXml('192.0.2.1', 'EXAMPLE.COM'));
        $emailRepository->save($email);
        $handler(new ProcessEmail($email->getId()->toRfc4122()));

        self::assertCount(1, $domainRepository->findAll());
        self::assertSame('example.com', $this->entityManager->getRepository(Report::class)->findOneBy(['email' => $email])?->getDomain());
        $this->entityManager->refresh($domain);
        self::assertNotNull($domain->getLastReportAt());
    }

    public function testInvokeUpdatesExistingReportWhenPresent(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $reportRepository = self::getContainer()->get(ReportRepository::class);
        $messageBus = $this->createMock(MessageBusInterface::class);

        $xmlContent = $this->validXml('198.51.100.10');
        $email = $this->createEmail('report.xml', $xmlContent);
        $emailRepository->save($email);

        $existingReport = new Report();
        $existingReport
            ->setEmail($email)
            ->setRawXML('<?xml version="1.0"?><old/>')
        ;
        $this->entityManager->persist($existingReport);
        $this->entityManager->flush();

        $messageBus
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ProcessReport::class))
            ->willReturnCallback(static fn (ProcessReport $message): Envelope => new Envelope($message))
        ;

        $handler = $this->createHandler(
            $emailRepository,
            $messageBus,
            $this->createStub(LoggerInterface::class),
        );

        $handler(new ProcessEmail($email->getId()->toRfc4122()));

        $this->entityManager->refresh($existingReport);
        self::assertSame($xmlContent, $existingReport->getRawXML());
    }

    public function testInvokeHandsOnAReportAnEarlierRunAlreadyStored(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $messageBus = $this->createMock(MessageBusInterface::class);

        // What a redelivery finds when the first run stored the report, and so
        // cleared the email, but failed before it dispatched ProcessReport.
        $email = $this->createEmail('report.xml');
        $emailRepository->save($email);

        $report = new Report();
        $report
            ->setEmail($email)
            ->setRawXML($this->validXml())
        ;
        $this->entityManager->persist($report);
        $this->entityManager->flush();
        $this->entityManager->refresh($email);

        $messageBus
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static fn (ProcessReport $message): bool => $message->reportId === $report->getId()?->toRfc4122()))
            ->willReturnCallback(static fn (ProcessReport $message): Envelope => new Envelope($message))
        ;

        $handler = $this->createHandler(
            $emailRepository,
            $messageBus,
            $this->createStub(LoggerInterface::class),
        );

        $handler(new ProcessEmail($email->getId()->toRfc4122()));
    }

    public function testInvokeDropsACopyOfAReportAlreadyReceived(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $reportRepository = self::getContainer()->get(ReportRepository::class);
        $messageBus = $this->createMock(MessageBusInterface::class);

        // A domain that lists two report addresses gets each report twice.
        $first = $this->createEmail('report.xml', $this->validXml(), 'first@example.com');
        $copy = $this->createEmail('report.xml', $this->validXml(), 'second@example.com');
        $emailRepository->save($first);
        $emailRepository->save($copy);
        $copyId = $copy->getId();
        self::assertNotNull($copyId);

        $messageBus
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(ProcessReport::class))
            ->willReturnCallback(static fn (ProcessReport $message): Envelope => new Envelope($message))
        ;

        $handler = $this->createHandler(
            $emailRepository,
            $messageBus,
            $this->createStub(LoggerInterface::class),
        );

        $handler(new ProcessEmail($first->getId()->toRfc4122()));
        $handler(new ProcessEmail($copyId->toRfc4122()));

        $this->entityManager->clear();
        self::assertCount(1, $reportRepository->findAll());
        self::assertNull($emailRepository->find($copyId));
        self::assertNotNull($emailRepository->find($first->getId()));
    }

    public function testInvokeReplacesAReportReadFromBrokenXmlWithAWholeCopy(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $reportRepository = self::getContainer()->get(ReportRepository::class);
        $messageBus = $this->createMock(MessageBusInterface::class);

        // The first copy is cut off after its first record.
        $cut = $this->createEmail('report.xml', $this->cutOff($this->twoRecordXml()), 'first@example.com');
        $whole = $this->createEmail('report.xml', $this->twoRecordXml(), 'second@example.com');
        $emailRepository->save($cut);
        $emailRepository->save($whole);
        $cutId = $cut->getId();
        self::assertNotNull($cutId);

        $messageBus
            ->expects(self::exactly(2))
            ->method('dispatch')
            ->willReturnCallback(static fn (ProcessReport $message): Envelope => new Envelope($message))
        ;
        $handler = $this->createHandler($emailRepository, $messageBus, $this->createStub(LoggerInterface::class));

        $handler(new ProcessEmail($cutId->toRfc4122()));
        $handler(new ProcessEmail($whole->getId()->toRfc4122()));

        $this->entityManager->clear();
        $reports = $reportRepository->findAll();
        self::assertCount(1, $reports);
        self::assertFalse($reports[0]->isRecovered());
        self::assertSame($whole->getId()?->toRfc4122(), $reports[0]->getEmail()?->getId()?->toRfc4122());
        self::assertNull($emailRepository->find($cutId));
    }

    public function testInvokeKeepsAWholeReportWhenABrokenCopyFollows(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $reportRepository = self::getContainer()->get(ReportRepository::class);
        $messageBus = $this->createMock(MessageBusInterface::class);

        $whole = $this->createEmail('report.xml', $this->twoRecordXml(), 'first@example.com');
        $cut = $this->createEmail('report.xml', $this->cutOff($this->twoRecordXml()), 'second@example.com');
        $again = $this->createEmail('report.xml', $this->cutOff($this->twoRecordXml()), 'third@example.com');
        $emailRepository->save($whole);
        $emailRepository->save($cut);
        $emailRepository->save($again);

        $messageBus
            ->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static fn (ProcessReport $message): Envelope => new Envelope($message))
        ;
        $handler = $this->createHandler($emailRepository, $messageBus, $this->createStub(LoggerInterface::class));

        $handler(new ProcessEmail($whole->getId()->toRfc4122()));
        $handler(new ProcessEmail($cut->getId()->toRfc4122()));
        $handler(new ProcessEmail($again->getId()->toRfc4122()));

        $this->entityManager->clear();
        self::assertCount(1, $reportRepository->findAll());
        self::assertNotNull($emailRepository->find($whole->getId()));
    }

    public function testInvokeKeepsTheFirstOfTwoEquallyBrokenCopies(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $messageBus = $this->createMock(MessageBusInterface::class);

        $first = $this->createEmail('report.xml', $this->cutOff($this->twoRecordXml()), 'first@example.com');
        $second = $this->createEmail('report.xml', $this->cutOff($this->twoRecordXml()), 'second@example.com');
        $emailRepository->save($first);
        $emailRepository->save($second);
        $secondId = $second->getId();
        self::assertNotNull($secondId);

        $messageBus
            ->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static fn (ProcessReport $message): Envelope => new Envelope($message))
        ;
        $handler = $this->createHandler($emailRepository, $messageBus, $this->createStub(LoggerInterface::class));

        $handler(new ProcessEmail($first->getId()->toRfc4122()));
        $handler(new ProcessEmail($secondId->toRfc4122()));

        $this->entityManager->clear();
        self::assertNull($emailRepository->find($secondId));
        self::assertNotNull($emailRepository->find($first->getId()));
    }

    public function testInvokeReadsAnAttachmentNamedInUpperCase(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $reportRepository = self::getContainer()->get(ReportRepository::class);
        $messageBus = $this->createMock(MessageBusInterface::class);

        $email = $this->createEmail('REPORT.XML', $this->validXml());
        $emailRepository->save($email);

        $messageBus
            ->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static fn (ProcessReport $message): Envelope => new Envelope($message))
        ;

        $handler = $this->createHandler($emailRepository, $messageBus, $this->createStub(LoggerInterface::class));
        $handler(new ProcessEmail($email->getId()->toRfc4122()));

        self::assertNotNull($reportRepository->findOneBy(['email' => $email]));
    }

    public function testInvokeLogsWhenExtensionUnsupported(): void
    {
        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $messageBus = $this->createMock(MessageBusInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        $email = $this->createEmail('report.zip');
        $emailRepository->save($email);

        $messageBus->expects(self::never())->method('dispatch');
        $logger
            ->expects(self::once())
            ->method('error')
            ->with(
                'Unsupported attachment extension.',
                self::callback(static fn (array $context): bool => 'zip' === ($context['extension'] ?? null)),
            )
        ;

        $handler = $this->createHandler(
            $emailRepository,
            $messageBus,
            $logger,
            self::getContainer()->get(BlocklistMatcher::class),
        );

        $handler(new ProcessEmail($email->getId()->toRfc4122()));
    }

    private function createHandler(
        EmailRepository $emailRepository,
        MessageBusInterface $messageBus,
        LoggerInterface $logger,
    ): ProcessEmailHandler {
        return new ProcessEmailHandler(
            $emailRepository,
            self::getContainer()->get(DomainRepository::class),
            self::getContainer()->get(ReportRepository::class),
            new ReportXMLProcessor(new NullLogger()),
            $this->entityManager,
            $messageBus,
            $logger,
            self::getContainer()->get(BlocklistMatcher::class),
        );
    }

    private function createEmail(string $filename, ?string $content = null, string $toAddress = 'recipient@example.com'): Email
    {
        $email = new Email();
        $email
            ->setCreatedAt(new \DateTimeImmutable('2024-01-01 10:00:00'))
            ->setFromAddress('sender@example.com')
            ->setToAddress($toAddress)
            ->setMessageId('<message@example.com>')
            ->setAttachmentFilename($filename)
            ->setAttachmentContentType('application/xml')
            ->setAttachmentContent($content)
        ;

        return $email;
    }

    private function validXml(string $sourceIp = '192.0.2.1', string $domain = 'example.com', string $reportId = 'test-report'): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feedback>
  <report_metadata>
    <org_name>Example</org_name>
    <email>org@example.com</email>
    <report_id>{$reportId}</report_id>
    <date_range>
      <begin>1700000000</begin>
      <end>1700086400</end>
    </date_range>
  </report_metadata>
  <policy_published>
    <domain>{$domain}</domain>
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
        <dkim>fail</dkim>
        <spf>fail</spf>
      </policy_evaluated>
    </row>
    <identifiers>
      <header_from>{$domain}</header_from>
    </identifiers>
    <auth_results>
      <dkim>
        <domain>{$domain}</domain>
        <selector>selector</selector>
        <result>pass</result>
      </dkim>
      <spf>
        <domain>{$domain}</domain>
        <result>pass</result>
      </spf>
    </auth_results>
  </record>
</feedback>
XML;
    }

    private function twoRecordXml(): string
    {
        $xml = $this->validXml('192.0.2.1');
        $second = substr($this->validXml('192.0.2.2'), (int) strpos($this->validXml('192.0.2.2'), '<record>'));

        return substr($xml, 0, (int) strrpos($xml, '</feedback>')).substr($second, 0, (int) strrpos($second, '</feedback>')).'</feedback>';
    }

    /**
     * The report as a reporter that stopped writing after the first record
     * would send it.
     */
    private function cutOff(string $xml): string
    {
        return substr($xml, 0, (int) strpos($xml, '</record>') + strlen('</record>'));
    }
}
