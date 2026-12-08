<?php

declare(strict_types=1);

namespace App\Service\Intake;

use App\Entity\Intake\Mailbox;
use App\Entity\Intake\MailboxLogEntry;
use App\Enum\Email\ReportSource;
use App\Enum\Intake\AfterImport;
use App\Enum\Notification\NotificationEvent;
use App\Service\DMARC\FailureReportIngestor;
use App\Service\DMARC\FailureReportReader;
use App\Service\DMARC\ReportXMLProcessor;
use App\Service\Notification\NotificationFactory;
use App\Service\Notification\Notifier;
use App\Service\Security\UnreadableSecretException;
use App\Service\TLS\TlsReportIngestor;
use App\Service\TLS\TlsReportParser;
use DirectoryTree\ImapEngine\Attachment;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\Mailbox as ImapMailbox;
use DirectoryTree\ImapEngine\MessageInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Reads the reports that arrived in a mailbox since the last look.
 *
 * Messages are found by UID, from where the last run stopped, so reading them
 * in a mail client changes nothing. They are fetched with BODY.PEEK, which
 * leaves them unread. A message that is not a report is never touched, and a
 * report email is marked, moved or deleted only once its report is stored.
 */
final readonly class MailboxPoller
{
    /**
     * The largest message looked at, the limit the mail gateway applied.
     */
    public const int MAX_MESSAGE_BYTES = 10 * 1024 * 1024;

    /**
     * A long backlog is read over several runs, so one mailbox cannot keep the
     * worker from everything else.
     */
    public const int MAX_MESSAGES_PER_RUN = 100;

    private const int MAX_ERROR_LENGTH = 500;
    private const int LOCK_TTL_SECONDS = 600;

    public function __construct(
        private MailboxConnector $connector,
        private ReportArchiveExtractor $extractor,
        private ReportXMLProcessor $xmlProcessor,
        private ReportIngestor $ingestor,
        private TlsReportIngestor $tlsIngestor,
        private FailureReportIngestor $failureIngestor,
        private EntityManagerInterface $entityManager,
        private LockFactory $lockFactory,
        private LoggerInterface $logger,
        private NotificationFactory $notificationFactory,
        private Notifier $notifier,
    ) {}

    public function poll(Mailbox $mailbox): PollResult
    {
        $result = new PollResult();

        $lock = $this->lockFactory->createLock('mailbox-poll-'.$mailbox->getId()->toRfc4122(), self::LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            $result->busy = true;

            return $result;
        }

        $client = null;
        $failuresBefore = $mailbox->getConsecutiveFailures();

        try {
            $client = $this->connector->connect($mailbox);
            $this->read($client, $mailbox, $result);
            $mailbox->recordSuccess(self::now());

            if ($result->imported > 0 || $result->skipped > 0) {
                $this->log($mailbox, MailboxLogEntry::INFO, sprintf(
                    'Read %d %s: %d %s stored, %d skipped.',
                    $result->looked,
                    1 === $result->looked ? 'message' : 'messages',
                    $result->imported,
                    1 === $result->imported ? 'report' : 'reports',
                    $result->skipped,
                ));
            }
        } catch (\Throwable $e) {
            $result->error = self::describe($e);
            $mailbox->recordFailure(self::now(), $result->error);
            $this->log($mailbox, MailboxLogEntry::ERROR, $result->error);
            $this->logger->warning('A mailbox could not be read.', [
                'exception' => $e,
                'mailbox' => $mailbox->getId()->toRfc4122(),
            ]);
        } finally {
            try {
                $client?->disconnect();
            } catch (\Throwable) {
                // The connection is going away either way.
            }

            $this->entityManager->flush();
            $lock->release();
        }

        $this->notifyChange($mailbox, $failuresBefore);

        return $result;
    }

    /**
     * Says when a mailbox starts failing and when it recovers, not on every
     * failed read in between.
     */
    private function notifyChange(Mailbox $mailbox, int $failuresBefore): void
    {
        $failures = $mailbox->getConsecutiveFailures();

        try {
            if (NotificationEvent::MAILBOX_FAILING_AFTER === $failures && $failuresBefore < $failures) {
                $this->notifier->notify($this->notificationFactory->mailboxFailing($mailbox));
            } elseif (0 === $failures && $failuresBefore >= NotificationEvent::MAILBOX_FAILING_AFTER) {
                $this->notifier->notify($this->notificationFactory->mailboxRecovered($mailbox));
            }
        } catch (\Throwable $e) {
            $this->logger->error('A mailbox notification could not be stored.', ['exception' => $e]);
        }
    }

    private function read(ImapMailbox $client, Mailbox $mailbox, PollResult $result): void
    {
        $folder = $client->folders()->find($mailbox->getFolder());
        if (null === $folder) {
            throw new MailboxException(sprintf('The folder "%s" does not exist.', $mailbox->getFolder()));
        }

        $status = $folder->status();
        $uidValidity = (int) ($status['UIDVALIDITY'] ?? 0);
        $uidNext = (int) ($status['UIDNEXT'] ?? 1);

        $lastUid = $mailbox->getLastUid();
        $firstRun = null === $lastUid || $mailbox->getUidValidity() !== $uidValidity;
        if ($firstRun && null !== $mailbox->getUidValidity()) {
            $this->log($mailbox, MailboxLogEntry::WARNING, 'The server numbered the folder anew, so it is read again from the start of the import window. Reports already stored are recognized.');
        }

        $from = $firstRun ? 1 : $lastUid + 1;
        $query = $folder->messages()->leaveUnread()->withSize()->withoutHeaders()->withoutBody()->uid($from, INF);
        if ($firstRun && $mailbox->getFirstImportDays() > 0) {
            $query->since(self::now()->modify(sprintf('-%d days', $mailbox->getFirstImportDays())));
        }

        $sizes = [];
        foreach ($query->get() as $message) {
            // A UID range ending in * always matches the newest message, even
            // one below the range, so the range is checked here again.
            if ($message->uid() >= $from) {
                $sizes[$message->uid()] = $message->size();
            }
        }
        ksort($sizes);

        if (count($sizes) > self::MAX_MESSAGES_PER_RUN) {
            $sizes = array_slice($sizes, 0, self::MAX_MESSAGES_PER_RUN, true);
            $result->more = true;
        }

        foreach ($sizes as $uid => $size) {
            ++$result->looked;
            $this->readMessage($client, $folder, $mailbox, $uid, $size, $uidValidity, $result);
            $mailbox->setCursor($uidValidity, $uid);
            $this->entityManager->flush();
        }

        if (!$result->more) {
            $mailbox->setCursor($uidValidity, max($mailbox->getLastUid() ?? 0, $uidNext - 1));
        }
    }

    private function readMessage(ImapMailbox $client, FolderInterface $folder, Mailbox $mailbox, int $uid, ?int $size, int $uidValidity, PollResult $result): void
    {
        if (null !== $size && $size > self::MAX_MESSAGE_BYTES) {
            $this->skip($mailbox, $result, $uid, 'Skipped a message larger than 10 MB.');

            return;
        }

        $message = $folder->messages()->leaveUnread()->withHeaders()->withBody()->find($uid);
        if (null === $message) {
            ++$result->skipped;

            return;
        }

        if (strlen((string) $message) > self::MAX_MESSAGE_BYTES) {
            $this->skip($mailbox, $result, $uid, 'Skipped a message larger than 10 MB.');

            return;
        }

        try {
            // A failure report holds the message that failed, which may have
            // attachments of its own, so it is looked for first.
            $failureReport = FailureReportReader::find($message);
            $attachments = null === $failureReport ? ReportAttachmentFinder::find($message) : [];
        } catch (\Throwable $e) {
            $this->logger->info('A message in a mailbox could not be parsed.', ['exception' => $e, 'uid' => $uid]);
            $this->skip($mailbox, $result, $uid, 'Skipped a message that could not be read.');

            return;
        }

        if (null !== $failureReport) {
            $this->finish($client, $message, $mailbox, $result, $uid, $this->failureIngestor->ingest($failureReport, ReportSource::MAILBOX, $mailbox));

            return;
        }

        // Ordinary mail, which is none of DMARCo's business.
        if ([] === $attachments) {
            ++$result->skipped;

            return;
        }

        // Several reports can come in one message: a mail client forwards a
        // selection of report emails as attachments of one message, and a
        // reporter can attach more than one. Each is read on its own.
        // A forwarded report is known by the reporter's own message, so a
        // copy that also arrived directly is recognized. Reports that would
        // share a Message-ID, because they came in one message or in
        // forwarded messages without one of their own, are told apart by
        // their place.
        $outerId = $message->messageId() ?? $this->fallbackMessageId($mailbox, $uidValidity, $uid);
        $messageIds = [];
        foreach ($attachments as ['message' => $carrier]) {
            $messageIds[] = $carrier->messageId() ?? $outerId;
        }
        $shared = array_count_values($messageIds);

        $outcomes = [];
        $places = [];
        foreach ($attachments as $i => ['attachment' => $attachment, 'message' => $carrier]) {
            $messageId = $messageIds[$i] ?? $outerId;
            if ($shared[$messageId] > 1) {
                $places[$messageId] = ($places[$messageId] ?? 0) + 1;
                $messageId = self::numbered($messageId, $places[$messageId]);
            }

            $outcome = $this->readAttachment($mailbox, $result, $uid, $attachment, $carrier, $message, $messageId);
            if (null === $outcome) {
                $outcomes[] = null;

                continue;
            }

            match ($outcome) {
                IngestOutcome::ACCEPTED => ++$result->imported,
                IngestOutcome::ALREADY_RECEIVED => ++$result->alreadyReceived,
                IngestOutcome::BLOCKED => $this->skip($mailbox, $result, $uid, 'Skipped a report from a sender on the blocklist.', MailboxLogEntry::INFO),
            };
            $outcomes[] = $outcome;
        }

        // The message is marked, moved or deleted only when every report in it
        // is stored. One that could not be read, or was blocked, keeps the
        // message where it is, as a single report would.
        if ([] !== $outcomes && [] === array_filter($outcomes, static fn (?IngestOutcome $outcome): bool => null === $outcome || IngestOutcome::BLOCKED === $outcome)) {
            $this->afterImport($client, $message, $mailbox);
        }
    }

    /**
     * Reads and stores one report attachment. Null when it is not a readable
     * report, which is logged as skipped.
     */
    private function readAttachment(Mailbox $mailbox, PollResult $result, int $uid, Attachment $attachment, MessageInterface $carrier, MessageInterface $message, string $messageId): ?IngestOutcome
    {
        try {
            $content = $this->extractor->extract($attachment->contents());
        } catch (ReportArchiveException $e) {
            $this->skip($mailbox, $result, $uid, 'Skipped an attachment: '.$e->getMessage());

            return null;
        }

        $isTlsReport = ReportArchiveExtractor::isJson($content);
        $problem = $isTlsReport ? TlsReportParser::problem($content) : $this->xmlProcessor->problem($content);
        if (null !== $problem) {
            $this->skip($mailbox, $result, $uid, $isTlsReport
                ? 'Skipped an attachment that is not a readable SMTP TLS report: '.$problem
                : 'Skipped an attachment that is not a readable DMARC aggregate report: '.$problem);

            return null;
        }

        $incoming = new IncomingReport(
            source: ReportSource::MAILBOX,
            messageId: $messageId,
            fromAddress: $carrier->from()?->email() ?? $message->from()?->email() ?? 'unknown',
            toAddress: $mailbox->getReportAddress() ?? ($message->to()[0] ?? null)?->email() ?? $mailbox->getUsername(),
            filename: $attachment->filename() ?? ($isTlsReport ? 'report.json' : 'report.xml'),
            content: $content,
            mailbox: $mailbox,
            imapUid: $uid,
        );

        return $isTlsReport ? $this->tlsIngestor->ingest($incoming) : $this->ingestor->ingest($incoming);
    }

    /**
     * A Message-ID with the place of one report among several in the same
     * message: <abc@example.com> becomes <abc+2@example.com>.
     */
    private static function numbered(string $messageId, int $position): string
    {
        $id = trim($messageId, " \t<>");
        $at = strrpos($id, '@');

        return false === $at
            ? sprintf('<%s+%d>', $id, $position)
            : sprintf('<%s+%d%s>', substr($id, 0, $at), $position, substr($id, $at));
    }

    private function finish(ImapMailbox $client, MessageInterface $message, Mailbox $mailbox, PollResult $result, int $uid, IngestOutcome $outcome): void
    {
        match ($outcome) {
            IngestOutcome::ACCEPTED => ++$result->imported,
            IngestOutcome::ALREADY_RECEIVED => ++$result->alreadyReceived,
            IngestOutcome::BLOCKED => $this->skip($mailbox, $result, $uid, 'Skipped a report from a sender on the blocklist.', MailboxLogEntry::INFO),
        };

        // A blocked report stays where it is, as if DMARCo had not seen it.
        if (IngestOutcome::BLOCKED !== $outcome) {
            $this->afterImport($client, $message, $mailbox);
        }
    }

    private function fallbackMessageId(Mailbox $mailbox, int $uidValidity, int $uid): string
    {
        return sprintf('<imap-%s-%d-%d@dmarco>', $mailbox->getId()->toRfc4122(), $uidValidity, $uid);
    }

    private function afterImport(ImapMailbox $client, MessageInterface $message, Mailbox $mailbox): void
    {
        match ($mailbox->getAfterImport()) {
            AfterImport::LEAVE => null,
            AfterImport::MARK_SEEN => $message->markSeen(),
            // Never expunged: that would remove every message marked deleted.
            AfterImport::DELETE => $message->markDeleted(),
            AfterImport::MOVE => $this->move($client, $message, (string) $mailbox->getMoveToFolder()),
        };
    }

    private function move(ImapMailbox $client, MessageInterface $message, string $target): void
    {
        if (in_array('MOVE', $client->capabilities(), true)) {
            $client->connection()->move($target, $message->uid());

            return;
        }

        // Without MOVE, a copy and a deletion mark do the same, short of the
        // expunge, which is left to the server or the mail client.
        $client->connection()->copy($target, $message->uid());
        $message->markDeleted();
    }

    private function skip(Mailbox $mailbox, PollResult $result, int $uid, string $reason, string $level = MailboxLogEntry::WARNING): void
    {
        ++$result->skipped;
        $this->log($mailbox, $level, $reason, ['uid' => $uid]);
    }

    /**
     * @param array<string, null|scalar> $context
     */
    private function log(Mailbox $mailbox, string $level, string $message, array $context = []): void
    {
        $this->entityManager->persist(new MailboxLogEntry($mailbox, $level, $message, $context));
    }

    /**
     * What went wrong, in words fit for the dashboard. The library's messages
     * redact what was sent, so no password reaches them.
     */
    private static function describe(\Throwable $e): string
    {
        $message = match (true) {
            $e instanceof UnreadableSecretException => 'The stored password cannot be read with this APP_ENCRYPTION_KEY. Enter it again.',
            default => trim($e->getMessage()),
        };

        return mb_substr('' === $message ? $e::class : $message, 0, self::MAX_ERROR_LENGTH);
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
