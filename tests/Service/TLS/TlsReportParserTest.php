<?php

declare(strict_types=1);

namespace App\Tests\Service\TLS;

use App\Service\TLS\TlsReportException;
use App\Service\TLS\TlsReportParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(TlsReportParser::class)]
final class TlsReportParserTest extends TestCase
{
    public function testReadsTheReportOfTheRfc(): void
    {
        $report = TlsReportParser::parse(self::rfcReport());

        self::assertSame('Company-X', $report->organizationName);
        self::assertSame('5065427c-23d3-47ca-b6e0-946ea0e8c4be', $report->reportId);
        self::assertSame('sts-reporting@company-x.example', $report->contactInfo);
        self::assertSame('2016-04-01T00:00:00+00:00', $report->begin->format(\DATE_ATOM));
        self::assertSame('2016-04-01T23:59:59+00:00', $report->end->format(\DATE_ATOM));

        self::assertCount(1, $report->policies);
        $policy = $report->policies[0];
        self::assertSame('sts', $policy->type);
        self::assertSame('company-y.example', $policy->domain);
        self::assertSame(['version: STSv1', 'mode: testing', 'mx: *.mail.company-y.example', 'max_age: 86400'], $policy->strings);
        // A string where the schema has a list.
        self::assertSame(['*.mail.company-y.example'], $policy->mxHosts);
        self::assertSame(5326, $policy->successfulSessions);
        self::assertSame(303, $policy->failedSessions);

        self::assertCount(2, $policy->failureDetails);
        self::assertSame([
            'additionalInformation' => null,
            'failedSessionCount' => 100,
            'failureReasonCode' => null,
            'receivingIp' => null,
            'receivingMxHelo' => null,
            'receivingMxHostname' => 'mx1.mail.company-y.example',
            'resultType' => 'certificate-expired',
            'sendingMtaIp' => '2001:db8:abcd:0012::1',
        ], $policy->failureDetails[0]);
        self::assertSame('X509_V_ERR_PROXY_PATH_LENGTH_EXCEEDED', $policy->failureDetails[1]['failureReasonCode']);
    }

    public function testTakesEmptyFieldsAsMissingAndAListOfMxHosts(): void
    {
        $report = TlsReportParser::parse((string) json_encode([
            'organization-name' => 'Reporter',
            'date-range' => ['start-datetime' => '2024-06-01T00:00:00Z', 'end-datetime' => '2024-06-01T23:59:59Z'],
            'contact-info' => '',
            'report-id' => 'r-1',
            'policies' => [[
                'policy' => ['policy-type' => 'no-policy-found', 'policy-domain' => 'Example.COM.', 'mx-host' => ['mx1.example.com', '']],
                'summary' => ['total-successful-session-count' => 10, 'total-failure-session-count' => 1],
                'failure-details' => [['result-type' => 'sts-policy-fetch-error', 'sending-mta-ip' => '', 'failed-session-count' => 1]],
            ]],
        ]));

        self::assertNull($report->contactInfo);
        self::assertSame('example.com', $report->policies[0]->domain);
        self::assertSame(['mx1.example.com'], $report->policies[0]->mxHosts);
        self::assertSame([], $report->policies[0]->strings);
        self::assertNull($report->policies[0]->failureDetails[0]['sendingMtaIp']);
    }

    public function testAcceptsAByteOrderMark(): void
    {
        self::assertNull(TlsReportParser::problem("\xEF\xBB\xBF".self::rfcReport()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenProvider(): iterable
    {
        $report = json_decode(self::rfcReport(), true, 512, JSON_THROW_ON_ERROR);

        yield 'not JSON' => ['{"organization-name": ', 'cannot be read'];
        yield 'a list' => ['[]', 'not an object'];
        yield 'no organization' => [self::without($report, 'organization-name'), 'no organization-name'];
        yield 'no report ID' => [self::without($report, 'report-id'), 'no report-id'];
        yield 'no date range' => [self::without($report, 'date-range'), 'no date-range'];
        yield 'no policies' => [self::with($report, 'policies', []), 'no policies'];
        yield 'not a date' => [self::with($report, 'date-range', ['start-datetime' => 'yesterday-ish', 'end-datetime' => '2016-04-01T23:59:59Z']), 'not a date'];
        yield 'ends before it starts' => [self::with($report, 'date-range', ['start-datetime' => '2016-04-02T00:00:00Z', 'end-datetime' => '2016-04-01T00:00:00Z']), 'ends before'];

        $negative = $report;
        $negative['policies'][0]['summary']['total-failure-session-count'] = -1;
        yield 'a negative count' => [(string) json_encode($negative), 'not a count'];

        $noDomain = $report;
        unset($noDomain['policies'][0]['policy']['policy-domain']);
        yield 'a policy without a domain' => [(string) json_encode($noDomain), 'no policy-domain'];
    }

    #[DataProvider('brokenProvider')]
    public function testSaysWhyAReportCannotBeRead(string $json, string $problem): void
    {
        self::assertStringContainsString($problem, (string) TlsReportParser::problem($json));

        $this->expectException(TlsReportException::class);
        TlsReportParser::parse($json);
    }

    /**
     * The example report of RFC 8460, section 4.8, one failure detail short.
     */
    public static function rfcReport(): string
    {
        return <<<'JSON'
{
  "organization-name": "Company-X",
  "date-range": {"start-datetime": "2016-04-01T00:00:00Z", "end-datetime": "2016-04-01T23:59:59Z"},
  "contact-info": "sts-reporting@company-x.example",
  "report-id": "5065427c-23d3-47ca-b6e0-946ea0e8c4be",
  "policies": [{
    "policy": {
      "policy-type": "sts",
      "policy-string": ["version: STSv1", "mode: testing", "mx: *.mail.company-y.example", "max_age: 86400"],
      "policy-domain": "company-y.example",
      "mx-host": "*.mail.company-y.example"
    },
    "summary": {"total-successful-session-count": 5326, "total-failure-session-count": 303},
    "failure-details": [{
      "result-type": "certificate-expired",
      "sending-mta-ip": "2001:db8:abcd:0012::1",
      "receiving-mx-hostname": "mx1.mail.company-y.example",
      "failed-session-count": 100
    }, {
      "result-type": "validation-failure",
      "sending-mta-ip": "198.51.100.62",
      "receiving-ip": "203.0.113.58",
      "receiving-mx-hostname": "mx-backup.mail.company-y.example",
      "failed-session-count": 203,
      "failure-reason-code": "X509_V_ERR_PROXY_PATH_LENGTH_EXCEEDED"
    }]
  }]
}
JSON;
    }

    /**
     * @param array<string, mixed> $report
     */
    private static function without(array $report, string $field): string
    {
        unset($report[$field]);

        return (string) json_encode($report);
    }

    /**
     * @param array<string, mixed> $report
     */
    private static function with(array $report, string $field, mixed $value): string
    {
        $report[$field] = $value;

        return (string) json_encode($report);
    }
}
