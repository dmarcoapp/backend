<?php

declare(strict_types=1);

namespace App\Tests\Service\DMARC;

use App\Service\DMARC\ReportXMLProcessor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @internal
 */
#[CoversClass(ReportXMLProcessor::class)]
final class ReportXMLProcessorTest extends TestCase
{
    public function testValidateRejectsInvalidXml(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        self::assertFalse($processor->validate('<feedback>'));
    }

    public function testValidateRejectsInvalidSourceIp(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        $invalidXml = $this->validXml('999.999.999.999');

        self::assertFalse($processor->validate($invalidXml));
    }

    public function testValidateAcceptsXmlWithoutNamespaceAndVendorSpecificNodes(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        self::assertTrue($processor->validate($this->validXmlWithVendorExtras()));
    }

    public function testValidateAcceptsSpfBeforeDkim(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $processor = new ReportXMLProcessor($logger);

        self::assertTrue($processor->validate($this->xmlWithAuthResults(<<<'XML'
<spf>
  <domain>example.com</domain>
  <result>pass</result>
</spf>
<dkim>
  <domain>example.com</domain>
  <selector>selector</selector>
  <result>pass</result>
</dkim>
XML)));
    }

    public function testValidateAcceptsDkimResultsSpreadAroundSpf(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        self::assertTrue($processor->validate($this->xmlWithAuthResults(<<<'XML'
<dkim>
  <domain>example.com</domain>
  <result>pass</result>
</dkim>
<spf>
  <domain>example.com</domain>
  <result>pass</result>
</spf>
<dkim>
  <domain>other.example</domain>
  <result>fail</result>
</dkim>
<spf>
  <domain>other.example</domain>
  <result>fail</result>
</spf>
XML)));
    }

    public function testValidateAcceptsAuthResultsWithoutSpf(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        self::assertTrue($processor->validate($this->xmlWithAuthResults(<<<'XML'
<dkim>
  <domain>example.com</domain>
  <result>pass</result>
</dkim>
XML)));
    }

    public function testValidateIgnoresUnknownElementInAuthResults(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        self::assertTrue($processor->validate($this->xmlWithAuthResults(<<<'XML'
<spf>
  <domain>example.com</domain>
  <result>pass</result>
</spf>
<arc>
  <result>pass</result>
</arc>
<dkim>
  <domain>example.com</domain>
  <result>pass</result>
</dkim>
XML)));
    }

    public function testDeserializeSpfBeforeDkimMatchesCorrectOrder(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        $spfFirst = $this->xmlWithAuthResults(<<<'XML'
<spf>
  <domain>example.com</domain>
  <result>pass</result>
</spf>
<dkim>
  <domain>example.com</domain>
  <selector>selector</selector>
  <result>pass</result>
</dkim>
XML);

        self::assertEquals(
            $processor->deserialize($this->validXml())->getRecord(),
            $processor->deserialize($spfFirst)->getRecord(),
        );
    }

    public function testDeserializeReturnsFeedbackDto(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $feedback = $processor->deserialize($this->validXml());

        self::assertSame('Example', $feedback->getReportMetadata()->getOrgName());
        self::assertSame('org@example.com', $feedback->getReportMetadata()->getEmail());
        self::assertSame('example.com', $feedback->getPolicyPublished()->getDomain());
        self::assertSame('192.0.2.1', $feedback->getRecord()[0]->getRow()->getSourceIp());
    }

    public function testValidateReturnsFalseAndLogsWhenTheReportLacksItsMetadata(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('DMARC report XML cannot be read.', ['reason' => 'The report has no <report_metadata>.']);

        $processor = new ReportXMLProcessor($logger);
        $withoutMetadata = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<feedback>
  <policy_published>
    <domain>example.com</domain>
    <adkim>r</adkim>
    <aspf>r</aspf>
    <p>none</p>
    <sp>none</sp>
    <pct>100</pct>
  </policy_published>
</feedback>
XML;

        self::assertFalse($processor->validate($withoutMetadata));
    }

    public function testValidateAcceptsRfc9990Report(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $processor = new ReportXMLProcessor($logger);

        self::assertTrue($processor->validate($this->rfc9990Xml()));
    }

    public function testValidateAcceptsRfc9990RecordWithoutSpf(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        self::assertTrue($processor->validate($this->rfc9990Xml(<<<'XML'
<dkim>
  <domain>example.com</domain>
  <selector>abc123</selector>
  <result>pass</result>
</dkim>
XML)));
    }

    public function testValidateAcceptsRfc9990SpfBeforeDkim(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        self::assertTrue($processor->validate($this->rfc9990Xml(<<<'XML'
<spf>
  <domain>example.com</domain>
  <result>pass</result>
</spf>
<dkim>
  <domain>example.com</domain>
  <selector>abc123</selector>
  <result>pass</result>
</dkim>
XML)));
    }

    public function testValidateAcceptsRfc9990ReportWithTwoSpfResults(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        self::assertTrue($processor->validate($this->rfc9990Xml(<<<'XML'
<spf>
  <domain>example.com</domain>
  <result>pass</result>
</spf>
<spf>
  <domain>other.example</domain>
  <result>fail</result>
</spf>
XML)));
    }

    public function testValidateAcceptsRfc9990DkimResultWithoutSelector(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $processor = new ReportXMLProcessor($logger);
        $xml = $this->rfc9990Xml(<<<'XML'
<dkim>
  <domain>example.com</domain>
  <result>pass</result>
</dkim>
<dkim>
  <domain>other.example</domain>
  <selector>abc123</selector>
  <result>fail</result>
</dkim>
XML);

        self::assertTrue($processor->validate($xml));

        $dkim = $processor->deserialize($xml)->getRecord()[0]->getAuthResults()->getDkim() ?? [];
        self::assertCount(2, $dkim);
        self::assertNull($dkim[0]->getSelector());
        self::assertSame('abc123', $dkim[1]->getSelector());
    }

    public function testValidateAcceptsPctInRfc9990Report(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $processor = new ReportXMLProcessor($logger);

        $withPct = str_replace('<np>none</np>', '<np>none</np><pct>100</pct>', $this->rfc9990Xml());

        self::assertTrue($processor->validate($withPct));
    }

    public function testValidateIgnoresUnknownElementInRfc9990PolicyPublished(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        $withRf = str_replace('<np>none</np>', '<np>none</np><rf>afrf</rf>', $this->rfc9990Xml());

        self::assertTrue($processor->validate($withRf));
    }

    public function testDeserializeRfc9990Report(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $feedback = $processor->deserialize($this->rfc9990Xml());

        $metadata = $feedback->getReportMetadata();
        self::assertSame('Sample Reporter', $metadata->getOrgName());
        self::assertSame('https://example-reporter.com/dmarc', $metadata->getExtraContactInfo());
        self::assertSame('3v98abbp8ya9n3va8yr8oa3ya', $metadata->getReportId());
        self::assertSame(302832000, $metadata->getDateRange()->getBegin());

        $policy = $feedback->getPolicyPublished();
        self::assertSame('example.com', $policy->getDomain());
        self::assertSame('quarantine', $policy->getP());
        self::assertSame('none', $policy->getNp());
        self::assertNull($policy->getAdkim());
        self::assertNull($policy->getPct());

        $record = $feedback->getRecord()[0];
        self::assertSame('192.0.2.123', $record->getRow()->getSourceIp());
        self::assertSame(123, $record->getRow()->getCount());
        self::assertSame('pass', $record->getRow()->getPolicyEvaluated()->getDisposition());
        self::assertSame('example.com', $record->getIdentifiers()->getHeaderFrom());

        $dkim = $record->getAuthResults()->getDkim() ?? [];
        self::assertCount(1, $dkim);
        self::assertSame('abc123', $dkim[0]->getSelector());
        self::assertSame('pass', $dkim[0]->getResult());

        $spf = $record->getAuthResults()->getSpf();
        self::assertCount(1, $spf);
        self::assertSame('example.com', $spf[0]->getDomain());
        self::assertSame('fail', $spf[0]->getResult());
    }

    public function testDeserializeRfc9990RecordWithoutSpf(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        $feedback = $processor->deserialize($this->rfc9990Xml(<<<'XML'
<dkim>
  <domain>example.com</domain>
  <selector>abc123</selector>
  <result>pass</result>
</dkim>
XML));

        self::assertSame([], $feedback->getRecord()[0]->getAuthResults()->getSpf());
    }

    public function testReadsAnEmptyAuthResults(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = $this->xmlWithAuthResults('');

        self::assertTrue($processor->validate($xml));
        $authResults = $processor->deserialize($xml)->getRecord()[0]->getAuthResults();
        self::assertSame([], $authResults->getDkim());
        self::assertSame([], $authResults->getSpf());
    }

    public function testReadsAPolicyWithoutAlignmentModesOrPct(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = str_replace(['<adkim>r</adkim>', '<aspf>r</aspf>', '<pct>100</pct>'], '', $this->validXml());

        self::assertTrue($processor->validate($xml));
        $policy = $processor->deserialize($xml)->getPolicyPublished();
        self::assertNull($policy->getAdkim());
        self::assertNull($policy->getAspf());
        self::assertNull($policy->getPct());
        self::assertSame('none', $policy->getP());
    }

    public function testReadsMetadataInAnyOrder(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = (string) preg_replace(
            '#<report_metadata>.*?</report_metadata>#s',
            '<report_metadata><report_id>first</report_id><date_range><end>1700086400</end><begin>1700000000</begin></date_range><org_name>Example</org_name></report_metadata>',
            $this->validXml(),
        );

        self::assertTrue($processor->validate($xml));
        $metadata = $processor->deserialize($xml)->getReportMetadata();
        self::assertSame('first', $metadata->getReportId());
        self::assertSame('Example', $metadata->getOrgName());
    }

    public function testNamesAReporterWithAnEmptyOrgNameByItsAddress(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = str_replace(
            ['<org_name>Example</org_name>', '<email>org@example.com</email>'],
            ['<org_name></org_name>', '<email>dmarc@Reports.Example.net</email>'],
            $this->validXml(),
        );

        self::assertSame('reports.example.net', $processor->deserialize($xml)->getReportMetadata()->getOrgName());
    }

    public function testReadsAnEmptyPolicyOverrideReason(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = str_replace('<spf>fail</spf>', '<spf>fail</spf><reason><type></type><comment></comment></reason>', $this->validXml());

        self::assertTrue($processor->validate($xml));
        self::assertSame([], $processor->deserialize($xml)->getRecord()[0]->getRow()->getPolicyEvaluated()->getReasons());
    }

    public function testReadsPolicyOverrideReasons(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = str_replace(
            '<spf>fail</spf>',
            '<spf>fail</spf><reason><type>Mailing_List</type></reason><reason><comment>seen before</comment></reason>',
            $this->validXml(),
        );

        $reasons = $processor->deserialize($xml)->getRecord()[0]->getRow()->getPolicyEvaluated()->getReasons();
        self::assertCount(2, $reasons);
        self::assertSame('mailing_list', $reasons[0]->getType());
        self::assertNull($reasons[0]->getComment());
        self::assertSame('other', $reasons[1]->getType());
        self::assertSame('seen before', $reasons[1]->getComment());
    }

    public function testReadsTheEnvelopeFrom(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        $identifiers = $processor->deserialize($this->validXmlWithVendorExtras())->getRecord()[0]->getIdentifiers();
        self::assertSame('bounce@example.com', $identifiers->getEnvelopeFrom());
        self::assertNull($processor->deserialize($this->validXml())->getRecord()[0]->getIdentifiers()->getEnvelopeFrom());
    }

    public function testReadsTheRfc9990FieldsAndTheEnvelopeRecipient(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = str_replace(
            ['<discovery_method>treewalk</discovery_method>', '<envelope_from>example.com</envelope_from>', '</generator>'],
            ['<discovery_method>treewalk</discovery_method><fo>1:d</fo>', '<envelope_to>Receiver.Example</envelope_to><envelope_from>example.com</envelope_from>', '</generator><error>Some records were dropped</error><error> </error>'],
            $this->rfc9990Xml(),
        );

        $feedback = $processor->deserialize($xml);
        $policy = $feedback->getPolicyPublished();
        self::assertSame('n', $policy->getTesting());
        self::assertSame('treewalk', $policy->getDiscoveryMethod());
        self::assertSame('1:d', $policy->getFo());
        self::assertSame('Example DMARC Aggregate Reporter v1.2', $feedback->getReportMetadata()->getGenerator());
        self::assertSame(['Some records were dropped'], $feedback->getReportMetadata()->getErrors());

        $record = $feedback->getRecord()[0];
        self::assertSame('receiver.example', $record->getIdentifiers()->getEnvelopeTo());
        self::assertSame('signature verified', $record->getAuthResults()->getDkim()[0]->getHumanResult());
        self::assertSame('no matching mechanism', $record->getAuthResults()->getSpf()[0]->getHumanResult());
        self::assertSame('mfrom', $record->getAuthResults()->getSpf()[0]->getScope());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function impossibleDateRangeProvider(): iterable
    {
        yield 'ends before it begins' => [1700086400, 1700000000];
        yield 'longer than a year' => [1600000000, 1700000000];
        yield 'in milliseconds' => [1700000000000, 1700086400000];
        yield 'begins next week' => [time() + 7 * 86400, time() + 8 * 86400];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('impossibleDateRangeProvider')]
    public function testRefusesADateRangeNoReportCanHave(int $begin, int $end): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = str_replace(
            ['<begin>1700000000</begin>', '<end>1700086400</end>'],
            ['<begin>'.$begin.'</begin>', '<end>'.$end.'</end>'],
            $this->validXml(),
        );

        self::assertFalse($processor->validate($xml));
        self::assertStringContainsString('date range', (string) $processor->problem($xml));
    }

    public function testAcceptsADateRangeThatBeginsWithinTheHourAndEndsTomorrow(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $begin = time() + 3600;
        $xml = str_replace(
            ['<begin>1700000000</begin>', '<end>1700086400</end>'],
            ['<begin>'.$begin.'</begin>', '<end>'.($begin + 86400).'</end>'],
            $this->validXml(),
        );

        self::assertTrue($processor->validate($xml));
    }

    public function testReadsAnRfc9990ReportWithoutItsNamespace(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = str_replace('<feedback xmlns="urn:ietf:params:xml:ns:dmarc-2.0">', '<feedback>', $this->rfc9990Xml());

        self::assertTrue($processor->validate($xml));
        $feedback = $processor->deserialize($xml);
        self::assertSame('none', $feedback->getPolicyPublished()->getNp());
        self::assertSame('pass', $feedback->getRecord()[0]->getRow()->getPolicyEvaluated()->getDisposition());
    }

    public function testLowerCasesResultAndPolicyWords(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = str_replace(
            ['<p>none</p>', '<disposition>none</disposition>', '<dkim>fail</dkim>', '<result>pass</result>'],
            ['<p>Reject</p>', '<disposition>Quarantine</disposition>', '<dkim>PASS</dkim>', '<result>Pass</result>'],
            $this->validXml(),
        );

        $feedback = $processor->deserialize($xml);
        $record = $feedback->getRecord()[0];
        self::assertSame('reject', $feedback->getPolicyPublished()->getP());
        self::assertSame('quarantine', $record->getRow()->getPolicyEvaluated()->getDisposition());
        self::assertSame('pass', $record->getRow()->getPolicyEvaluated()->getDkim());
        self::assertSame('pass', ($record->getAuthResults()->getDkim() ?? [])[0]->getResult());
    }

    public function testLowerCasesThePolicyDomain(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = str_replace('<domain>example.com</domain>', '<domain>Example.COM</domain>', $this->validXml());

        self::assertSame('example.com', $processor->deserialize($xml)->getPolicyPublished()->getDomain());
    }

    public function testReadsTheOldNamesOfSpfErrors(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $spf = $processor->deserialize($this->xmlWithAuthResults(<<<'XML'
<spf>
  <domain>example.com</domain>
  <result>unknown</result>
</spf>
<spf>
  <domain>example.com</domain>
  <result>error</result>
</spf>
XML))->getRecord()[0]->getAuthResults()->getSpf();

        self::assertSame('temperror', $spf[0]->getResult());
        self::assertSame('permerror', $spf[1]->getResult());
    }

    public function testFillsInWhatARecordLeavesOut(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = (string) preg_replace(
            ['#<policy_evaluated>.*?</policy_evaluated>#s', '#<identifiers>.*?</identifiers>#s'],
            ['', '<identities><header_from>mail.example.com</header_from></identities>'],
            $this->validXml(),
        );

        $record = $processor->deserialize($xml)->getRecord()[0];
        self::assertSame('none', $record->getRow()->getPolicyEvaluated()->getDisposition());
        self::assertSame('fail', $record->getRow()->getPolicyEvaluated()->getDkim());
        self::assertSame('fail', $record->getRow()->getPolicyEvaluated()->getSpf());
        self::assertSame('mail.example.com', $record->getIdentifiers()->getHeaderFrom());

        $withoutIdentifiers = (string) preg_replace('#<identifiers>.*?</identifiers>#s', '', $this->validXml());
        self::assertSame('example.com', $processor->deserialize($withoutIdentifiers)->getRecord()[0]->getIdentifiers()->getHeaderFrom());
    }

    public function testLeavesOutARecordWithAnUnreadableSourceIpAndKeepsTheRest(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('warning');
        $logger->expects(self::never())->method('error');
        $processor = new ReportXMLProcessor($logger);

        $valid = $this->validXml();
        preg_match('#<record>.*</record>#s', $valid, $matches);
        $xml = str_replace($matches[0], str_replace('192.0.2.1', 'not-an-ip', $matches[0]).$matches[0], $valid);

        self::assertTrue($processor->validate($xml));
        $records = $processor->deserialize($xml)->getRecord();
        self::assertCount(1, $records);
        self::assertSame('192.0.2.1', $records[0]->getRow()->getSourceIp());
    }

    public function testDropsTheZoneOfAnIpv6SourceIp(): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());

        self::assertSame(
            'fe80::1',
            $processor->deserialize($this->validXml('fe80::1%eth0'))->getRecord()[0]->getRow()->getSourceIp(),
        );
    }

    public function testReadsAReportWithAByteThatIsNotUtf8(): void
    {
        $feedback = new ReportXMLProcessor(new NullLogger())
            ->deserialize(str_replace('<org_name>Example</org_name>', "<org_name>Ex\xE1mple</org_name>", $this->validXml()));

        self::assertSame('Ex?mple', $feedback->getReportMetadata()->getOrgName());
        self::assertCount(1, $feedback->getRecord());
    }

    public function testReadsAnAddressWrittenInAngleBrackets(): void
    {
        $feedback = new ReportXMLProcessor(new NullLogger())
            ->deserialize(str_replace('<email>org@example.com</email>', '<email><org@example.com></email>', $this->validXml()));

        self::assertSame('org@example.com', $feedback->getReportMetadata()->getEmail());
        self::assertSame('example.com', $feedback->getPolicyPublished()->getDomain());
    }

    public function testReadsAReportInsideAnElementLeftOpen(): void
    {
        $xml = str_replace(
            '<feedback>',
            '<xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema"><feedback>',
            $this->validXml(),
        );
        $feedback = new ReportXMLProcessor(new NullLogger())->deserialize($xml);

        self::assertSame('test-report', $feedback->getReportMetadata()->getReportId());
        self::assertCount(1, $feedback->getRecord());
    }

    public function testLogsAReportReadWithTheParsersRecovery(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info');

        new ReportXMLProcessor($logger)
            ->deserialize(str_replace('<email>org@example.com</email>', '<email><org@example.com></email>', $this->validXml()));
    }

    public function testRefusesADocumentTypeEvenInABrokenReport(): void
    {
        $xml = str_replace('<feedback>', "<!DOCTYPE feedback>\n<feedback><broken", $this->validXml());

        self::assertFalse(new ReportXMLProcessor(new NullLogger())->validate($xml));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadableReportProvider(): iterable
    {
        yield 'no report ID' => ['<report_id>test-report</report_id>', ''];
        yield 'no organization or address' => ['<org_name>Example</org_name>
    <email>org@example.com</email>', '<org_name> </org_name>'];
        yield 'no date range' => ['<begin>1700000000</begin>', ''];
        yield 'no policy domain' => ['<domain>example.com</domain>', ''];
        yield 'another root' => ['<feedback>', '<report>'];
        yield 'negative count' => ['<count>1</count>', '<count>-1</count>'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableReportProvider')]
    public function testRefusesAReportWithoutWhatIdentifiesIt(string $search, string $replace): void
    {
        $processor = new ReportXMLProcessor(new NullLogger());
        $xml = str_replace($search, $replace, $this->validXml());
        if ('<report>' === $replace) {
            $xml = str_replace('</feedback>', '</report>', $xml);
        }

        self::assertFalse($processor->validate($xml));
    }

    private function validXml(string $sourceIp = '192.0.2.1'): string
    {
        return $this->xmlWithAuthResults(<<<'XML'
<dkim>
  <domain>example.com</domain>
  <selector>selector</selector>
  <result>pass</result>
</dkim>
<spf>
  <domain>example.com</domain>
  <result>pass</result>
</spf>
XML, $sourceIp);
    }

    private function xmlWithAuthResults(string $authResults, string $sourceIp = '192.0.2.1'): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feedback>
  <report_metadata>
    <org_name>Example</org_name>
    <email>org@example.com</email>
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
        <dkim>fail</dkim>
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

    private function validXmlWithVendorExtras(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<feedback>
  <version>2.0</version>
  <report_metadata>
    <org_name>Example</org_name>
    <email>org@example.com</email>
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
    <fo>1</fo>
  </policy_published>
  <record>
    <row>
      <source_ip>192.0.2.1</source_ip>
      <count>1</count>
      <policy_evaluated>
        <disposition>none</disposition>
        <dkim>fail</dkim>
        <spf>fail</spf>
      </policy_evaluated>
    </row>
    <identifiers>
      <header_from>example.com</header_from>
      <envelope_from>bounce@example.com</envelope_from>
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
        <scope>mfrom</scope>
      </spf>
    </auth_results>
  </record>
</feedback>
XML;
    }

    /**
     * The sample report from RFC 9990, Appendix B, with the optional
     * elements that RFC 7489 does not have.
     */
    private function rfc9990Xml(?string $authResults = null): string
    {
        $authResults ??= <<<'XML'
<dkim>
  <domain>example.com</domain>
  <result>pass</result>
  <selector>abc123</selector>
  <human_result lang="en">signature verified</human_result>
</dkim>
<spf>
  <domain>example.com</domain>
  <scope>mfrom</scope>
  <result>fail</result>
  <human_result>no matching mechanism</human_result>
</spf>
XML;

        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feedback xmlns="urn:ietf:params:xml:ns:dmarc-2.0">
  <version>1.0</version>
  <report_metadata>
    <org_name>Sample Reporter</org_name>
    <email>report_sender@example-reporter.com</email>
    <extra_contact_info lang="en">https://example-reporter.com/dmarc</extra_contact_info>
    <report_id>3v98abbp8ya9n3va8yr8oa3ya</report_id>
    <date_range>
      <begin>302832000</begin>
      <end>302918399</end>
    </date_range>
    <generator>Example DMARC Aggregate Reporter v1.2</generator>
  </report_metadata>
  <policy_published>
    <domain>example.com</domain>
    <p>quarantine</p>
    <sp>none</sp>
    <np>none</np>
    <testing>n</testing>
    <discovery_method>treewalk</discovery_method>
  </policy_published>
  <extension>
    <note xmlns="https://example-reporter.com/dmarc-extension">sample</note>
  </extension>
  <record>
    <row>
      <source_ip>192.0.2.123</source_ip>
      <count>123</count>
      <policy_evaluated>
        <disposition>pass</disposition>
        <dkim>pass</dkim>
        <spf>fail</spf>
        <reason>
          <type>policy_test_mode</type>
          <comment lang="en">t=y in the DMARC record</comment>
        </reason>
      </policy_evaluated>
    </row>
    <identifiers>
      <envelope_from>example.com</envelope_from>
      <header_from>example.com</header_from>
    </identifiers>
    <auth_results>
{$authResults}
    </auth_results>
  </record>
</feedback>
XML;
    }
}
