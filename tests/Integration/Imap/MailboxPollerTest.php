<?php

declare(strict_types=1);

namespace App\Tests\Integration\Imap;

use App\DTO\Input\Intake\MailboxInput;
use App\Entity\DMARC\FailureReport;
use App\Entity\Email\Email;
use App\Entity\Intake\Mailbox;
use App\Entity\Intake\MailboxLogEntry;
use App\Entity\Notification\Notification;
use App\Entity\TLS\TlsReport;
use App\Enum\Email\ReportSource;
use App\Enum\Notification\NotificationEvent;
use App\Repository\Intake\MailboxRepository;
use App\Service\Intake\MailboxEditor;
use App\Service\Intake\MailboxPoller;
use App\Service\Intake\MailboxTester;
use App\Tests\Api\ApiIntegrationTestCase;
use DirectoryTree\ImapEngine\Mailbox as ImapMailbox;
use DirectoryTree\ImapEngine\MessageInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Reads a real IMAP server, GreenMail, over TLS with a certificate checked
 * against a test CA. Skipped unless the server is there, see
 * start-greenmail.sh beside this file.
 *
 * @internal
 */
#[CoversClass(MailboxPoller::class)]
#[CoversClass(MailboxTester::class)]
#[Group('imap')]
final class MailboxPollerTest extends ApiIntegrationTestCase
{
    private const string PASSWORD = 'imap-test-password';

    private string $username;

    protected function setUp(): void
    {
        parent::setUp();

        if (false === getenv('IMAP_TEST_HOST')) {
            self::markTestSkipped('No test IMAP server. Start one with tests/Integration/Imap/start-greenmail.sh.');
        }

        // The report is stored, and processing it is not this test's business.
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));
        self::getContainer()->set(MessageBusInterface::class, $bus);

        $this->removeReportData();
        $this->username = 'dmarc-'.bin2hex(random_bytes(6)).'@example.test';
        HttpClient::create()->request('POST', self::api().'/api/user', [
            'json' => ['email' => $this->username, 'login' => $this->username, 'password' => self::PASSWORD],
        ])->getStatusCode();
    }

    public function testStoresAReportAndLeavesOtherMailAlone(): void
    {
        $this->append($this->reportEmail('first'));
        $this->append($this->ordinaryEmail());
        $mailbox = $this->mailbox();

        $result = $this->poller()->poll($mailbox);

        self::assertNull($result->error);
        self::assertSame(2, $result->looked);
        self::assertSame(1, $result->imported);
        self::assertSame(1, $result->skipped);

        $emails = $this->entityManager->getRepository(Email::class)->findBy(['source' => ReportSource::MAILBOX]);
        self::assertCount(1, $emails);
        self::assertSame('noreply-dmarc-support@google.com', $emails[0]->getFromAddress());
        self::assertSame('dmarc@example.test', $emails[0]->getToAddress());

        $messages = $this->messages('INBOX');
        self::assertTrue($messages['report-first']->isSeen());
        self::assertFalse($messages['ordinary']->isSeen());

        // The next read starts where this one stopped.
        $again = $this->poller()->poll($mailbox);
        self::assertSame(0, $again->looked);
        self::assertNotNull($mailbox->getLastSuccessAt());
    }

    public function testLeavingChangesNothing(): void
    {
        $this->append($this->reportEmail('leave'));

        $result = $this->poller()->poll($this->mailbox(new MailboxInput(afterImport: 'leave')));

        self::assertSame(1, $result->imported);
        self::assertFalse($this->messages('INBOX')['report-leave']->isSeen());
    }

    public function testMovesTheReportAndNothingElse(): void
    {
        $this->client()->folders()->create('DMARC-Done');
        $this->append($this->reportEmail('move'));
        $this->append($this->ordinaryEmail());

        $result = $this->poller()->poll($this->mailbox(new MailboxInput(afterImport: 'move', moveToFolder: 'DMARC-Done')));

        self::assertSame(1, $result->imported);
        self::assertSame(['ordinary'], array_keys($this->messages('INBOX')));
        self::assertSame(['report-move'], array_keys($this->messages('DMARC-Done')));
    }

    public function testDeletingNeverExpungesTheUsersOwnMail(): void
    {
        // Mail the user marked deleted and has not expunged yet.
        $this->append($this->ordinaryEmail(), ['\\Deleted']);
        $this->append($this->reportEmail('delete'));

        $result = $this->poller()->poll($this->mailbox(new MailboxInput(afterImport: 'delete')));

        self::assertSame(1, $result->imported);
        $messages = $this->messages('INBOX');
        self::assertSame(['ordinary', 'report-delete'], array_keys($messages));
        self::assertTrue($messages['report-delete']->isDeleted());
    }

    public function testLeavesAZipBombWhereItIsAndSaysSo(): void
    {
        $this->append($this->reportEmail('bomb', $this->zip(str_repeat(' ', 9 * 1024 * 1024)), 'application/zip', 'bomb.zip'));
        $mailbox = $this->mailbox();

        $result = $this->poller()->poll($mailbox);

        self::assertSame(0, $result->imported);
        self::assertSame(1, $result->skipped);
        self::assertFalse($this->messages('INBOX')['report-bomb']->isSeen());

        $entries = $this->entityManager->getRepository(MailboxLogEntry::class)->findBy(['mailbox' => $mailbox]);
        self::assertStringContainsString('size limit', $entries[0]->getMessage());
    }

    public function testRecordsAPasswordTheServerRefuses(): void
    {
        $mailbox = $this->mailbox(password: 'wrong');

        $result = $this->poller()->poll($mailbox);

        self::assertNotNull($result->error);
        self::assertStringNotContainsString('wrong', $result->error);
        self::assertSame(1, $mailbox->getConsecutiveFailures());
        self::assertFalse(self::getContainer()->get(MailboxTester::class)->test($mailbox)->ok);
    }

    public function testSaysOnceWhenAMailboxStartsFailingAndWhenItRecovers(): void
    {
        $this->entityManager->createQuery('DELETE FROM '.Notification::class)->execute();
        $mailbox = $this->mailbox(password: 'wrong');

        for ($i = 0; $i < NotificationEvent::MAILBOX_FAILING_AFTER + 1; ++$i) {
            $this->poller()->poll($mailbox);
        }
        self::assertSame([NotificationEvent::MAILBOX_FAILING], $this->notificationEvents());

        self::getContainer()->get(MailboxEditor::class)->update($mailbox, new MailboxInput(password: self::PASSWORD));
        $result = $this->poller()->poll($mailbox);

        self::assertNull($result->error);
        self::assertSame([NotificationEvent::MAILBOX_FAILING, NotificationEvent::MAILBOX_RECOVERED], $this->notificationEvents());
    }

    public function testStoresATlsReportAndAFailureReport(): void
    {
        $this->append($this->reportEmail(
            'tls',
            (string) gzencode($this->tlsReportJson()),
            'application/tlsrpt+gzip',
            'google.com!example.com!1700000000!1700086399!001.json.gz',
        ));
        $this->append($this->failureReportEmail());
        $mailbox = $this->mailbox();

        $result = $this->poller()->poll($mailbox);

        self::assertNull($result->error);
        self::assertSame(2, $result->imported);
        self::assertSame(0, $result->skipped);

        $tls = $this->entityManager->getRepository(TlsReport::class)->findAll();
        self::assertCount(1, $tls);
        self::assertSame(ReportSource::MAILBOX, $tls[0]->getSource());
        self::assertSame($mailbox->getId()->toRfc4122(), $tls[0]->getMailbox()?->getId()->toRfc4122());
        self::assertSame(3, $tls[0]->getFailedSessions());

        $failures = $this->entityManager->getRepository(FailureReport::class)->findAll();
        self::assertCount(1, $failures);
        self::assertSame('example.com', $failures[0]->getReportedDomain());
        self::assertSame('192.0.2.25', $failures[0]->getSourceIp());

        // Neither became an aggregate report.
        self::assertSame([], $this->entityManager->getRepository(Email::class)->findAll());
        $messages = $this->messages('INBOX');
        self::assertTrue($messages['report-tls']->isSeen());
        self::assertTrue($messages['ruf']->isSeen());
    }

    public function testReadsEveryReportInAMessage(): void
    {
        // Two report emails forwarded as attachments of one message.
        $this->append($this->messageWith('forwarded', [
            ['message/rfc822', 'first.eml', $this->reportEmail('forwarded-1'), false],
            ['message/rfc822', 'second.eml', $this->reportEmail('forwarded-2'), false],
        ]));
        // Two reports attached to one message.
        $this->append($this->messageWith('two', [
            ['application/gzip', 'one.xml.gz', (string) gzencode($this->reportXml('two-1')), true],
            ['application/gzip', 'two.xml.gz', (string) gzencode($this->reportXml('two-2')), true],
        ]));
        // Two forwarded report emails without a Message-ID of their own.
        $this->append($this->messageWith('anonymous', [
            ['message/rfc822', 'first.eml', (string) preg_replace('/^Message-ID: .*\r\n/m', '', $this->reportEmail('anonymous-1')), false],
            ['message/rfc822', 'second.eml', (string) preg_replace('/^Message-ID: .*\r\n/m', '', $this->reportEmail('anonymous-2')), false],
        ]));
        // A readable report beside a broken one.
        $this->append($this->messageWith('mixed', [
            ['application/gzip', 'good.xml.gz', (string) gzencode($this->reportXml('mixed-1')), true],
            ['application/gzip', 'bad.xml.gz', 'not gzip', true],
        ]));
        $mailbox = $this->mailbox();

        $result = $this->poller()->poll($mailbox);

        self::assertNull($result->error);
        self::assertSame(4, $result->looked);
        self::assertSame(7, $result->imported);
        self::assertSame(1, $result->skipped);

        $emails = $this->entityManager->getRepository(Email::class)->findBy(['source' => ReportSource::MAILBOX]);
        self::assertCount(7, $emails);
        $messageIds = array_map(static fn (Email $email): string => (string) $email->getMessageId(), $emails);
        self::assertCount(7, array_unique($messageIds));
        self::assertCount(2, array_filter($messageIds, static fn (string $id): bool => 1 === preg_match('/^<two-[0-9a-f]+\+[12]@example\.test>$/', $id)));

        $messages = $this->messages('INBOX');
        self::assertTrue($messages['forwarded']->isSeen());
        self::assertTrue($messages['two']->isSeen());
        self::assertTrue($messages['anonymous']->isSeen());
        // The broken report keeps its message where it was.
        self::assertFalse($messages['mixed']->isSeen());

        // Read again, nothing is stored twice.
        $mailbox->setCursor((int) $mailbox->getUidValidity(), 0);
        $again = $this->poller()->poll($mailbox);
        self::assertSame(0, $again->imported);
        self::assertSame(7, $again->alreadyReceived);
    }

    public function testATestSeesTheFolders(): void
    {
        $result = self::getContainer()->get(MailboxTester::class)->test($this->mailbox());

        self::assertTrue($result->ok, (string) $result->error);
        self::assertContains('INBOX', $result->folders);
    }

    private function mailbox(?MailboxInput $change = null, string $password = self::PASSWORD): Mailbox
    {
        $editor = self::getContainer()->get(MailboxEditor::class);
        $mailbox = $editor->create(new MailboxInput(
            name: 'Test '.bin2hex(random_bytes(3)),
            host: (string) getenv('IMAP_TEST_HOST'),
            port: (int) (getenv('IMAP_TEST_PORT') ?: 3993),
            security: 'tls',
            username: $this->username,
            password: $password,
            reportAddress: 'dmarc@example.test',
            firstImportDays: 1,
        ));
        if (null !== $change) {
            $editor->update($mailbox, $change);
        }
        self::getContainer()->get(MailboxRepository::class)->save($mailbox);

        return $mailbox;
    }

    /**
     * @return list<NotificationEvent>
     */
    private function notificationEvents(): array
    {
        $notifications = $this->entityManager->getRepository(Notification::class)->findBy([], ['createdAt' => 'ASC', 'id' => 'ASC']);

        return array_map(static fn (Notification $notification): NotificationEvent => $notification->getEvent(), $notifications);
    }

    private function poller(): MailboxPoller
    {
        return self::getContainer()->get(MailboxPoller::class);
    }

    private function client(): ImapMailbox
    {
        $client = new ImapMailbox([
            'encryption' => 'ssl',
            'host' => (string) getenv('IMAP_TEST_HOST'),
            'password' => self::PASSWORD,
            'port' => (int) (getenv('IMAP_TEST_PORT') ?: 3993),
            'username' => $this->username,
            'validate_cert' => true,
        ]);
        $client->connect();

        return $client;
    }

    /**
     * @param list<string> $flags
     */
    private function append(string $message, array $flags = []): void
    {
        $this->client()->inbox()->messages()->append($message, $flags);
    }

    /**
     * The messages of a folder, keyed by the subject they were given here.
     *
     * @return array<string, MessageInterface>
     */
    private function messages(string $folder): array
    {
        $found = $this->client()->folders()->find($folder);
        self::assertNotNull($found);

        $messages = [];
        foreach ($found->messages()->leaveUnread()->withHeaders()->withFlags()->get() as $message) {
            $messages[(string) $message->subject()] = $message;
        }
        ksort($messages);

        return $messages;
    }

    private function reportEmail(string $name, ?string $attachment = null, string $type = 'application/gzip', string $filename = 'google.com!example.com!1700000000!1700086400.xml.gz'): string
    {
        $attachment ??= (string) gzencode($this->reportXml($name));
        $encoded = chunk_split(base64_encode($attachment), 76, "\r\n");

        return implode("\r\n", [
            'From: Google <noreply-dmarc-support@google.com>',
            'To: dmarc@example.test',
            'Subject: report-'.$name,
            'Message-ID: <'.$name.'-'.bin2hex(random_bytes(4)).'@google.com>',
            'Date: '.date(DATE_RFC2822),
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="part"',
            '',
            '--part',
            'Content-Type: text/plain',
            '',
            'This is an aggregate report.',
            '--part',
            'Content-Type: '.$type.'; name="'.$filename.'"',
            'Content-Disposition: attachment; filename="'.$filename.'"',
            'Content-Transfer-Encoding: base64',
            '',
            $encoded.'--part--',
            '',
        ]);
    }

    /**
     * A message with these attachments: type, file name, content, and
     * whether the content is sent in base64.
     *
     * @param list<array{string, string, string, bool}> $attachments
     */
    private function messageWith(string $subject, array $attachments): string
    {
        $lines = [
            'From: Operator <operator@example.test>',
            'To: dmarc@example.test',
            'Subject: '.$subject,
            'Message-ID: <'.$subject.'-'.bin2hex(random_bytes(4)).'@example.test>',
            'Date: '.date(DATE_RFC2822),
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="outer"',
            '',
            '--outer',
            'Content-Type: text/plain',
            '',
            'Reports attached.',
        ];
        foreach ($attachments as [$type, $filename, $content, $base64]) {
            array_push(
                $lines,
                '--outer',
                'Content-Type: '.$type.'; name="'.$filename.'"',
                'Content-Disposition: attachment; filename="'.$filename.'"',
            );
            if ($base64) {
                array_push($lines, 'Content-Transfer-Encoding: base64', '', rtrim(chunk_split(base64_encode($content), 76, "\r\n")));
            } else {
                array_push($lines, '', $content);
            }
        }
        array_push($lines, '--outer--', '');

        return implode("\r\n", $lines);
    }

    private function tlsReportJson(): string
    {
        return (string) json_encode([
            'organization-name' => 'Google Inc.',
            'date-range' => ['start-datetime' => '2023-11-14T00:00:00Z', 'end-datetime' => '2023-11-14T23:59:59Z'],
            'contact-info' => 'smtp-tls-reporting@google.com',
            'report-id' => 'imap-tls-'.$this->username,
            'policies' => [[
                'policy' => ['policy-type' => 'sts', 'policy-domain' => 'example.com', 'mx-host' => ['mx.example.com']],
                'summary' => ['total-successful-session-count' => 40, 'total-failure-session-count' => 3],
                'failure-details' => [['result-type' => 'certificate-expired', 'sending-mta-ip' => '209.85.220.41', 'failed-session-count' => 3]],
            ]],
        ]);
    }

    private function failureReportEmail(): string
    {
        return implode("\r\n", [
            'From: DMARC <dmarc-ruf@receiver.example>',
            'To: dmarc@example.test',
            'Subject: ruf',
            'Message-ID: <ruf-'.bin2hex(random_bytes(4)).'@receiver.example>',
            'Date: '.date(DATE_RFC2822),
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=feedback-report; boundary="r"',
            '',
            '--r',
            'Content-Type: text/plain',
            '',
            'A message from example.com failed DMARC.',
            '--r',
            'Content-Type: message/feedback-report',
            '',
            'Feedback-Type: auth-failure',
            'Version: 1',
            'Source-IP: 192.0.2.25',
            'Reported-Domain: example.com',
            'Auth-Failure: dmarc',
            '',
            '--r',
            'Content-Type: message/rfc822',
            '',
            'From: someone@example.com',
            'Subject: Hello',
            '',
            'Hello.',
            '--r--',
            '',
        ]);
    }

    private function ordinaryEmail(): string
    {
        return implode("\r\n", [
            'From: Colleague <colleague@example.test>',
            'To: dmarc@example.test',
            'Subject: ordinary',
            'Message-ID: <ordinary-'.bin2hex(random_bytes(4)).'@example.test>',
            'Date: '.date(DATE_RFC2822),
            '',
            'Lunch?',
            '',
        ]);
    }

    private function reportXml(string $id): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feedback>
  <report_metadata>
    <org_name>google.com</org_name>
    <email>noreply-dmarc-support@google.com</email>
    <report_id>imap-{$id}-{$this->username}</report_id>
    <date_range><begin>1700000000</begin><end>1700086400</end></date_range>
  </report_metadata>
  <policy_published><domain>example.com</domain><adkim>r</adkim><aspf>r</aspf><p>none</p><sp>none</sp><pct>100</pct></policy_published>
  <record>
    <row><source_ip>192.0.2.1</source_ip><count>1</count><policy_evaluated><disposition>none</disposition><dkim>pass</dkim><spf>pass</spf></policy_evaluated></row>
    <identifiers><header_from>example.com</header_from></identifiers>
    <auth_results><dkim><domain>example.com</domain><result>pass</result></dkim><spf><domain>example.com</domain><result>pass</result></spf></auth_results>
  </record>
</feedback>
XML;
    }

    private function zip(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'dmarco-test-');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('report.xml', $content);
        $zip->close();
        $zipped = (string) file_get_contents($path);
        unlink($path);

        return $zipped;
    }

    private static function api(): string
    {
        return rtrim((string) (getenv('IMAP_TEST_API') ?: 'http://localhost:18080'), '/');
    }
}
