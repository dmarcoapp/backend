<?php

declare(strict_types=1);

namespace App\Tests\Service\DMARC;

use App\Service\DMARC\FailureReportReader;
use DirectoryTree\ImapEngine\FileMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(FailureReportReader::class)]
final class FailureReportReaderTest extends TestCase
{
    public function testReadsAFailureReport(): void
    {
        $report = FailureReportReader::find(new FileMessage(self::failureReport()));

        self::assertNotNull($report);
        self::assertSame('ruf-1@receiver.example', $report->message->messageId());
        self::assertSame('example.com', $report->reportedDomain);
        self::assertSame('192.0.2.25', $report->sourceIp);
        self::assertSame('dmarc', $report->authFailure);
        self::assertSame('reject', $report->deliveryResult);
        self::assertSame('2026-12-07T08:15:00+00:00', $report->arrivalDate?->format(\DATE_ATOM));
        self::assertSame('bounce@sender.example', $report->originalMailFrom);
        self::assertSame('user@receiver.example', $report->originalRcptTo);
        self::assertSame('Lua/1.0', $report->userAgent);
        self::assertSame('ceo@example.com', $report->originalFrom);
        self::assertSame('Invoice overdue', $report->originalSubject);
        self::assertStringContainsString('Subject: Invoice overdue', (string) $report->originalHeaders);
        self::assertStringNotContainsString('Please pay', (string) $report->originalHeaders);

        // Every field is kept, a folded one unfolded and a repeated one whole.
        self::assertSame(['receiver.example; dmarc=fail header.from=example.com; spf=fail smtp.mailfrom=sender.example'], $report->fields['authentication-results']);
        self::assertSame(['https://receiver.example/a', 'https://receiver.example/b'], $report->fields['reported-uri']);
    }

    public function testReadsAFeedbackPartInAMixedMessageThatIsBase64Encoded(): void
    {
        $feedback = chunk_split(base64_encode("Feedback-Type: auth-failure\r\nUser-Agent: Reporter/1.0\r\nVersion: 1\r\nSource-IP: 198.51.100.7\r\nReported-Domain: example.org\r\n"));
        $message = <<<EML
From: reports@receiver.example
To: ruf@example.org
Subject: DMARC failure report
Message-ID: <mixed@receiver.example>
MIME-Version: 1.0
Content-Type: multipart/mixed; boundary="b1"

--b1
Content-Type: text/plain

A message failed.
--b1
Content-Type: message/feedback-report; name="ATT00001"
Content-Disposition: attachment; filename="ATT00001"
Content-Transfer-Encoding: base64

{$feedback}
--b1--
EML;

        $report = FailureReportReader::find(new FileMessage($message));

        self::assertNotNull($report);
        self::assertSame('example.org', $report->reportedDomain);
        self::assertSame('198.51.100.7', $report->sourceIp);
        self::assertNull($report->originalHeaders);
    }

    public function testFindsAReportForwardedAsAnAttachment(): void
    {
        $forward = "From: admin@example.com\r\nTo: dmarc@example.com\r\nSubject: FW: report\r\nMessage-ID: <forward@example.com>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"outer\"\r\n\r\n--outer\r\nContent-Type: text/plain\r\n\r\nSee attached.\r\n--outer\r\nContent-Type: message/rfc822\r\nContent-Disposition: attachment; filename=\"report.eml\"\r\n\r\n".self::failureReport()."\r\n--outer--\r\n";

        $report = FailureReportReader::find(new FileMessage($forward));

        self::assertNotNull($report);
        // Known by the reporter's own message, not the forward.
        self::assertSame('ruf-1@receiver.example', $report->message->messageId());
    }

    public function testLeavesOtherFeedbackAndOrdinaryMailAlone(): void
    {
        $abuse = str_replace('Feedback-Type: auth-failure', 'Feedback-Type: abuse', self::failureReport());

        self::assertNull(FailureReportReader::find(new FileMessage($abuse)));
        self::assertNull(FailureReportReader::find(new FileMessage("From: a@example.com\r\nSubject: hi\r\n\r\nHello.\r\n")));
    }

    public function testReadsAPlainTextReportWithoutAFeedbackPart(): void
    {
        $report = FailureReportReader::find(new FileMessage(self::plainTextReport()));

        self::assertNotNull($report);
        self::assertSame('example.com', $report->reportedDomain);
        self::assertSame('203.0.113.68', $report->sourceIp);
        self::assertSame('dmarc', $report->authFailure);
        self::assertSame('delivered', $report->deliveryResult);
        self::assertSame('2026-12-07T21:16:09+00:00', $report->arrivalDate?->format(\DATE_ATOM));
        self::assertSame('user@example.com', $report->originalFrom);
        self::assertSame('Payment from your account', $report->originalSubject);
        self::assertStringStartsWith('Received: from [203.0.113.68]', (string) $report->originalHeaders);
        self::assertSame(['no'], $report->fields['spf-alignment']);
        self::assertSame(['None, Accept'], $report->fields['dmarc-results']);
        // A field in the copied headers is the forger's, not the report's.
        self::assertArrayNotHasKey('subject', $report->fields);
    }

    public function testFindsAPlainTextReportForwardedAsAnAttachment(): void
    {
        $forward = "From: admin@example.com\r\nTo: dmarc@example.com\r\nSubject: FW: report\r\nMessage-ID: <forward-text@example.com>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"outer\"\r\n\r\n--outer\r\nContent-Type: text/plain\r\n\r\nSee attached.\r\n--outer\r\nContent-Type: message/rfc822\r\nContent-Disposition: attachment; filename=\"report.eml\"\r\n\r\n".self::plainTextReport()."\r\n--outer--\r\n";

        $report = FailureReportReader::find(new FileMessage($forward));

        self::assertNotNull($report);
        self::assertSame('text-1@mailgate.example.net', $report->message->messageId());
    }

    public function testDoesNotTakeTheOpeningFromTheCopiedHeaders(): void
    {
        $text = "From: someone@example.com\r\nSubject: hi\r\nMessage-ID: <x@example.com>\r\n\r\nHello.\r\n\r\n------ This is a copy of the headers\r\n\r\nSubject: A message claiming to be from you has failed\r\n  Sender IP Address: 192.0.2.1\r\n";

        self::assertNull(FailureReportReader::find(new FileMessage($text)));
    }

    public function testLeavesPlainTextWithoutASourceAlone(): void
    {
        $text = str_replace('Sender IP Address: 203.0.113.68', 'Sender IP Address: unknown', self::plainTextReport());

        self::assertNull(FailureReportReader::find(new FileMessage($text)));
    }

    public function testMakesTextFitForTheDatabase(): void
    {
        self::assertSame('ab?c', FailureReportReader::text("a\0b\xFFc"));
    }

    private static function plainTextReport(): string
    {
        return <<<'EML'
From: no-reply@mailgate.example.net
To: dmarc@example.com
Subject: DMARC Forensic Report for example.com from IP 203.0.113.68
Message-ID: <text-1@mailgate.example.net>
Date: Mon, 07 Dec 2026 23:16:09 +0200
MIME-Version: 1.0
Content-Type: multipart/report; boundary="b"

--b
Content-Type: text/plain; charset="us-ascii"

A message claiming to be from you has failed the published DMARC policy for your domain.

  Sender Domain: example.com
  Sender IP Address: 203.0.113.68
  Received date: Mon, 07 Dec 2026 23:16:09 +0200
  SPF Alignment: no
  DKIM Alignment: no
  DMARC Results: None, Accept

------ This is a copy of the headers that were received before the error was detected.

Received: from [203.0.113.68] (helo=client.example)
	by mailgate.example.net with esmtp; Mon, 07 Dec 2026 23:16:08 +0200
From: <user@example.com>
Subject: Payment from your account
To: <user@example.com>

--b--
EML;
    }

    private static function failureReport(): string
    {
        return <<<EML
From: DMARC Reports <reports@receiver.example>
To: ruf@example.com
Subject: Report Domain: example.com Submitter: receiver.example
Message-ID: <ruf-1@receiver.example>
Date: Mon, 07 Dec 2026 08:20:00 +0000
MIME-Version: 1.0
Content-Type: multipart/report; report-type=feedback-report; boundary="r1"

--r1
Content-Type: text/plain; charset="US-ASCII"

A message from example.com failed DMARC.
--r1
Content-Type: message/feedback-report

Feedback-Type: auth-failure
User-Agent: Lua/1.0
Version: 1.0
Original-Mail-From: <bounce@sender.example>
Original-Rcpt-To: <user@receiver.example>
Arrival-Date: Mon, 07 Dec 2026 08:15:00 +0000
Source-IP: 192.0.2.25
Authentication-Results: receiver.example; dmarc=fail header.from=example.com;
 spf=fail smtp.mailfrom=sender.example
Reported-Domain: example.com
Delivery-Result: reject
Auth-Failure: dmarc
Reported-URI: https://receiver.example/a
Reported-URI: https://receiver.example/b

--r1
Content-Type: message/rfc822

From: CEO <ceo@example.com>
To: user@receiver.example
Subject: Invoice overdue
Message-ID: <forged@sender.example>

Please pay the invoice.
--r1--
EML;
    }
}
