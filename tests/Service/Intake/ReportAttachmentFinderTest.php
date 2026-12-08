<?php

declare(strict_types=1);

namespace App\Tests\Service\Intake;

use App\Service\Intake\ReportAttachmentFinder;
use DirectoryTree\ImapEngine\FileMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ReportAttachmentFinder::class)]
final class ReportAttachmentFinderTest extends TestCase
{
    private const string REPORT = '<?xml version="1.0"?><feedback/>';

    public function testFindsAReportAttachedToTheMessage(): void
    {
        $found = ReportAttachmentFinder::find(new FileMessage(self::reportEmail()));

        self::assertCount(1, $found);
        self::assertSame('google.com!example.com!1700000000!1700086399.xml.gz', $found[0]['attachment']->filename());
        self::assertSame(self::REPORT, gzdecode($found[0]['attachment']->contents()));
        self::assertSame('noreply-dmarc-support@google.com', $found[0]['message']->from()?->email());
    }

    public function testFindsAReportForwardedAsAnAttachment(): void
    {
        $found = ReportAttachmentFinder::find(new FileMessage(self::forward(self::reportEmail())));

        self::assertCount(1, $found);
        self::assertSame(self::REPORT, gzdecode($found[0]['attachment']->contents()));
        // The reporter's message, not the forward.
        self::assertSame('noreply-dmarc-support@google.com', $found[0]['message']->from()?->email());
        self::assertSame('report-1@google.com', $found[0]['message']->messageId());
    }

    public function testFindsAReportForwardedAsAnEmlFile(): void
    {
        $found = ReportAttachmentFinder::find(new FileMessage(self::forward(self::reportEmail(), 'application/octet-stream; name="report.eml"', 'report.eml')));

        self::assertCount(1, $found);
        self::assertSame('noreply-dmarc-support@google.com', $found[0]['message']->from()?->email());
    }

    public function testFindsAReportForwardedTwice(): void
    {
        $found = ReportAttachmentFinder::find(new FileMessage(self::forward(self::forward(self::reportEmail()))));

        self::assertCount(1, $found);
        self::assertSame('noreply-dmarc-support@google.com', $found[0]['message']->from()?->email());
    }

    public function testDoesNotGoDeeperThanTwoForwards(): void
    {
        self::assertSame([], ReportAttachmentFinder::find(new FileMessage(self::forward(self::forward(self::forward(self::reportEmail()))))));
    }

    public function testFindsNothingInOrdinaryMail(): void
    {
        $ordinary = "From: friend@example.net\r\nTo: dmarc@example.com\r\nSubject: Hello\r\nMessage-ID: <hello@example.net>\r\n\r\nJust saying hi.\r\n";

        self::assertSame([], ReportAttachmentFinder::find(new FileMessage($ordinary)));
        self::assertSame([], ReportAttachmentFinder::find(new FileMessage(self::forward($ordinary))));
    }

    private static function reportEmail(): string
    {
        $attachment = chunk_split(base64_encode((string) gzencode(self::REPORT)));

        return <<<EML
            From: noreply-dmarc-support@google.com\r
            To: dmarc@example.com\r
            Subject: Report domain: example.com Submitter: google.com\r
            Message-ID: <report-1@google.com>\r
            MIME-Version: 1.0\r
            Content-Type: multipart/mixed; boundary="report"\r
            \r
            --report\r
            Content-Type: text/plain\r
            \r
            This is an aggregate report.\r
            --report\r
            Content-Type: application/gzip; name="google.com!example.com!1700000000!1700086399.xml.gz"\r
            Content-Disposition: attachment; filename="google.com!example.com!1700000000!1700086399.xml.gz"\r
            Content-Transfer-Encoding: base64\r
            \r
            {$attachment}\r
            --report--\r

            EML;
    }

    /**
     * A message forwarded as an attachment, the way Outlook and Exchange
     * rules do it.
     */
    private static function forward(string $message, string $contentType = 'message/rfc822', ?string $filename = null): string
    {
        $boundary = 'fwd-'.bin2hex(random_bytes(4));
        $disposition = null === $filename ? 'attachment' : sprintf('attachment; filename="%s"', $filename);

        return <<<EML
            From: admin@example.com\r
            To: dmarc@example.com\r
            Subject: FW: DMARC report\r
            Message-ID: <{$boundary}@example.com>\r
            MIME-Version: 1.0\r
            Content-Type: multipart/mixed; boundary="{$boundary}"\r
            \r
            --{$boundary}\r
            Content-Type: text/plain\r
            \r
            Forwarded by a mail rule.\r
            --{$boundary}\r
            Content-Type: {$contentType}\r
            Content-Disposition: {$disposition}\r
            \r
            {$message}\r
            --{$boundary}--\r

            EML;
    }
}
