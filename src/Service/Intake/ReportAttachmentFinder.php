<?php

declare(strict_types=1);

namespace App\Service\Intake;

use DirectoryTree\ImapEngine\Attachment;
use DirectoryTree\ImapEngine\FileMessage;
use DirectoryTree\ImapEngine\MessageInterface;

/**
 * Finds the report attachments of a message, also inside the messages it
 * carries as attachments: a mail rule that forwards reports "as attachment",
 * as Exchange and Outlook do, wraps each report email in another. Each
 * report comes with the message that carried it, whose sender and
 * Message-ID are the reporter's own.
 */
final class ReportAttachmentFinder
{
    /** A forward of a forward is still read; deeper nesting is not. */
    private const int MAX_DEPTH = 2;

    /**
     * @return list<array{attachment: Attachment, message: MessageInterface}>
     */
    public static function find(MessageInterface $message): array
    {
        return self::search($message, 0);
    }

    /**
     * @return list<array{attachment: Attachment, message: MessageInterface}>
     */
    private static function search(MessageInterface $message, int $depth): array
    {
        $found = [];
        foreach ($message->attachments() as $attachment) {
            if (self::isMessage($attachment)) {
                if ($depth < self::MAX_DEPTH) {
                    array_push($found, ...self::search(new FileMessage($attachment->contents()), $depth + 1));
                }

                continue;
            }

            if (ReportArchiveExtractor::isReportCandidate($attachment->filename(), $attachment->contentType())) {
                $found[] = ['attachment' => $attachment, 'message' => $message];
            }
        }

        return $found;
    }

    private static function isMessage(Attachment $attachment): bool
    {
        return 'message/rfc822' === strtolower(trim(explode(';', $attachment->contentType())[0]))
            || str_ends_with(strtolower(trim((string) $attachment->filename())), '.eml');
    }
}
