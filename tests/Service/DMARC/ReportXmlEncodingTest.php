<?php

declare(strict_types=1);

namespace App\Tests\Service\DMARC;

use App\Service\DMARC\ReportXMLProcessor;
use App\Service\DMARC\ReportXmlEncoding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @internal
 */
#[CoversClass(ReportXmlEncoding::class)]
final class ReportXmlEncodingTest extends TestCase
{
    public function testLeavesValidUtf8AsItIs(): void
    {
        $xml = $this->report('<?xml version="1.0" encoding="UTF-8"?>', 'bücher.example');

        self::assertSame($xml, ReportXmlEncoding::toUtf8($xml));
    }

    public function testReplacesAByteThatIsNotUtf8(): void
    {
        // As a reporter sent it: a Windows-1252 quote in a UTF-8 report.
        $xml = $this->report('<?xml version="1.0" encoding="UTF-8" ?>', "bad_byte\x91");

        $stored = ReportXmlEncoding::toUtf8($xml);

        self::assertTrue(mb_check_encoding($stored, 'UTF-8'));
        self::assertSame('bad_byte?', $this->headerFrom($stored));
    }

    public function testReplacesAByteThatIsNotUtf8WithoutADeclaration(): void
    {
        $stored = ReportXmlEncoding::toUtf8($this->report('', "bad\xFFbyte"));

        self::assertTrue(mb_check_encoding($stored, 'UTF-8'));
        self::assertSame('bad?byte', $this->headerFrom($stored));
    }

    public function testConvertsTheEncodingADocumentDeclares(): void
    {
        $xml = $this->report("<?xml version='1.0' encoding='ISO-8859-1'?>", "b\xFCcher.example");

        $stored = ReportXmlEncoding::toUtf8($xml);

        self::assertStringStartsWith("<?xml version='1.0' encoding='UTF-8'?>", $stored);
        self::assertSame('bücher.example', $this->headerFrom($stored));
    }

    public function testConvertsUtf16WithAByteOrderMark(): void
    {
        $xml = "\xFF\xFE".mb_convert_encoding($this->report('<?xml version="1.0" encoding="UTF-16"?>', 'bücher.example'), 'UTF-16LE', 'UTF-8');

        $stored = ReportXmlEncoding::toUtf8($xml);

        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $stored);
        self::assertSame('bücher.example', $this->headerFrom($stored));
    }

    public function testReadsAnUnknownEncodingAsUtf8(): void
    {
        $stored = ReportXmlEncoding::toUtf8($this->report('<?xml version="1.0" encoding="x-made-up"?>', "a\x91b"));

        self::assertTrue(mb_check_encoding($stored, 'UTF-8'));
        self::assertStringNotContainsString("\0", $stored);
    }

    public function testDropsNulBytes(): void
    {
        self::assertSame('<feedback></feedback>', ReportXmlEncoding::toUtf8("<feedback>\0</feedback>"));
    }

    private function headerFrom(string $xml): ?string
    {
        return new ReportXMLProcessor(new NullLogger())->deserialize($xml)->getRecord()[0]->getIdentifiers()->getHeaderFrom();
    }

    private function report(string $declaration, string $headerFrom): string
    {
        return <<<XML
{$declaration}
<feedback>
  <report_metadata>
    <org_name>Example</org_name>
    <email>dmarc@example.net</email>
    <report_id>encoding</report_id>
    <date_range><begin>1700000000</begin><end>1700086399</end></date_range>
  </report_metadata>
  <policy_published><domain>example.com</domain><p>none</p></policy_published>
  <record>
    <row>
      <source_ip>192.0.2.1</source_ip>
      <count>1</count>
      <policy_evaluated><disposition>none</disposition><dkim>pass</dkim><spf>pass</spf></policy_evaluated>
    </row>
    <identifiers><header_from>{$headerFrom}</header_from></identifiers>
    <auth_results><spf><domain>example.com</domain><result>pass</result></spf></auth_results>
  </record>
</feedback>
XML;
    }
}
