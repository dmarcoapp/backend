<?php

declare(strict_types=1);

namespace App\Service\DMARC;

use DirectoryTree\ImapEngine\FileMessage;
use DirectoryTree\ImapEngine\MessageInterface;
use ZBateson\MailMimeParser\Message\IMessagePart;

/**
 * Finds a DMARC failure report (RFC 6591) in a message and reads it.
 *
 * Such a report is an ARF message (RFC 5965): a part of type
 * message/feedback-report with Feedback-Type auth-failure, beside the
 * message that failed or its headers. Some reporters send it in a
 * multipart/mixed rather than a multipart/report, so the part decides, not
 * the outer type. A mail rule that forwards it as an attachment wraps it in
 * another message, which is looked into as well.
 */
final class FailureReportReader
{
    /** A forward of a forward is still read; deeper nesting is not. */
    private const int MAX_DEPTH = 2;
    private const int MAX_FIELD_LENGTH = 255;
    private const int MAX_FIELDS = 200;

    /**
     * The failure report a message carries, or null when it carries none.
     */
    public static function find(MessageInterface $message): ?FailureReportData
    {
        return self::search($message, 0);
    }

    /**
     * Brings text to what the database stores: valid UTF-8 without NUL bytes.
     */
    public static function text(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            $value = mb_scrub($value, 'UTF-8');
        }

        return str_replace("\0", '', $value);
    }

    private static function search(MessageInterface $message, int $depth): ?FailureReportData
    {
        $parsed = $message->parse();

        $feedback = null;
        $original = null;
        foreach ($parsed->getAllParts() as $part) {
            $type = strtolower($part->getContentType());
            if ('message/feedback-report' === $type && null === $feedback) {
                $feedback = $part;
            } elseif (in_array($type, ['message/rfc822', 'text/rfc822-headers'], true) && null === $original && $part !== $parsed) {
                $original = $part;
            }
        }

        if (null !== $feedback) {
            $fields = self::fields((string) $feedback->getContent());
            if ('auth-failure' !== strtolower($fields['feedback-type'][0] ?? '')) {
                return null;
            }

            return self::data($message, $fields, $original);
        }

        if ($depth >= self::MAX_DEPTH) {
            return null;
        }

        foreach ($message->attachments() as $attachment) {
            $type = strtolower(trim(explode(';', $attachment->contentType())[0]));
            if ('message/rfc822' === $type || str_ends_with(strtolower(trim((string) $attachment->filename())), '.eml')) {
                $found = self::search(new FileMessage($attachment->contents()), $depth + 1);
                if (null !== $found) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * The header block at the start of a failed message's copy, with its From
     * address and Subject.
     *
     * @return array{?string, ?string, ?string}
     */
    private static function headers(?string $content): array
    {
        if (null === $content) {
            return [null, null, null];
        }

        $content = str_replace("\r\n", "\n", $content);
        $end = strpos($content, "\n\n");
        $block = self::text(rtrim(false === $end ? $content : substr($content, 0, $end)));
        if ('' === $block) {
            return [null, null, null];
        }

        $headers = new FileMessage($block."\n\n");

        return [$block, self::limit($headers->from()?->email()), self::limit($headers->subject())];
    }

    /**
     * @param array<string, list<string>> $fields
     */
    private static function data(MessageInterface $message, array $fields, ?IMessagePart $original): FailureReportData
    {
        [$originalHeaders, $originalFrom, $originalSubject] = self::headers(null === $original ? null : (string) $original->getContent());

        return new FailureReportData(
            message: $message,
            fields: $fields,
            reportedDomain: self::domain($fields['reported-domain'][0] ?? null),
            sourceIp: self::ip($fields['source-ip'][0] ?? null),
            authFailure: self::limit(strtolower($fields['auth-failure'][0] ?? ''), 64),
            deliveryResult: self::limit(strtolower($fields['delivery-result'][0] ?? ''), 64),
            arrivalDate: self::date($fields['arrival-date'][0] ?? null),
            originalMailFrom: self::limit(trim($fields['original-mail-from'][0] ?? '', '<> ')),
            originalRcptTo: self::limit(trim($fields['original-rcpt-to'][0] ?? '', '<> ')),
            originalFrom: $originalFrom,
            originalSubject: $originalSubject,
            userAgent: self::limit($fields['user-agent'][0] ?? null),
            originalHeaders: $originalHeaders,
        );
    }

    /**
     * The fields of a message/feedback-report part, which are written like
     * mail headers: a name, a colon, a value, folded onto lines that start
     * with white space. A field can repeat, so each name has a list.
     *
     * @return array<string, list<string>>
     */
    private static function fields(string $content): array
    {
        $content = preg_replace('/\r\n?/', "\n", self::text($content)) ?? '';
        // Unfold first, so a value is one line.
        $content = preg_replace('/\n[ \t]+/', ' ', $content) ?? '';

        $fields = [];
        $count = 0;
        foreach (explode("\n", $content) as $line) {
            if (1 !== preg_match('/^([!-9;-~]+):[ \t]*(.*)$/', $line, $matches)) {
                continue;
            }
            if (++$count > self::MAX_FIELDS) {
                break;
            }
            $fields[strtolower($matches[1])][] = trim($matches[2]);
        }
        ksort($fields);

        return $fields;
    }

    private static function limit(?string $value, int $length = self::MAX_FIELD_LENGTH): ?string
    {
        $value = null === $value ? '' : trim(self::text($value));

        return '' === $value ? null : mb_substr($value, 0, $length);
    }

    private static function domain(?string $value): ?string
    {
        $value = self::limit(strtolower(rtrim(trim((string) $value), '.')));

        return null === $value || str_contains($value, ' ') ? null : $value;
    }

    private static function ip(?string $value): ?string
    {
        $value = trim((string) $value, " \t[]");

        return false === filter_var($value, FILTER_VALIDATE_IP) ? null : $value;
    }

    private static function date(?string $value): ?\DateTimeImmutable
    {
        if (null === $value || '' === trim($value)) {
            return null;
        }

        try {
            return new \DateTimeImmutable(trim($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
