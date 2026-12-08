<?php

declare(strict_types=1);

namespace App\Service\DMARC;

/**
 * Brings report XML to UTF-8 before it is stored: the database keeps text
 * only as valid UTF-8, and refuses anything else outright.
 *
 * A document in another encoding it declares, such as ISO-8859-1, is
 * converted, and its declaration says UTF-8 from then on, so it still reads
 * the same. In a document that declares UTF-8, or no encoding, which means
 * UTF-8, a byte that is not UTF-8 becomes a question mark, as the report
 * reader does when it parses such a report.
 */
final class ReportXmlEncoding
{
    private const string DECLARATION = '/^(\xEF\xBB\xBF)?(\s*<\?xml[^>]*?encoding\s*=\s*)(["\'])([^"\']*)\3/i';

    public static function toUtf8(string $xml): string
    {
        // A byte order mark tells UTF-16 apart; the declaration cannot be
        // read before the document is converted.
        if (str_starts_with($xml, "\xFF\xFE") || str_starts_with($xml, "\xFE\xFF")) {
            $xml = mb_convert_encoding(substr($xml, 2), 'UTF-8', str_starts_with($xml, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');

            return self::declareUtf8(self::clean($xml));
        }

        $declared = 1 === preg_match(self::DECLARATION, $xml, $matches) ? strtolower(trim($matches[4])) : 'utf-8';
        if (!in_array($declared, ['utf-8', 'utf8', 'us-ascii', 'ascii', ''], true)) {
            try {
                $converted = mb_convert_encoding($xml, 'UTF-8', $declared);
            } catch (\ValueError) {
                // An encoding PHP does not know: read as UTF-8, as the
                // parser would have to.
                $converted = null;
            }
            if (null !== $converted) {
                return self::declareUtf8(self::clean($converted));
            }
        }

        return self::clean($xml);
    }

    /**
     * Valid UTF-8, without the NUL bytes XML does not allow either.
     */
    private static function clean(string $xml): string
    {
        if (!mb_check_encoding($xml, 'UTF-8')) {
            $xml = mb_scrub($xml, 'UTF-8');
        }

        return str_replace("\0", '', $xml);
    }

    private static function declareUtf8(string $xml): string
    {
        return (string) preg_replace(self::DECLARATION, '$1$2$3UTF-8$3', $xml, 1);
    }
}
