<?php

declare(strict_types=1);

namespace App\Service\TLS;

/**
 * Reads an SMTP TLS report, the JSON document of RFC 8460.
 *
 * Reporters do not all follow the schema to the letter: mx-host comes as a
 * string or a list, and optional fields come empty instead of left out. What
 * the dashboard needs is checked; anything else is taken as it comes and kept
 * in the stored document.
 */
final class TlsReportParser
{
    private const int MAX_FIELD_LENGTH = 255;
    private const int MAX_POLICY_TYPE_LENGTH = 32;
    private const int MAX_DEPTH = 32;

    private const array FAILURE_FIELDS = [
        'additional-information' => 'additionalInformation',
        'failure-reason-code' => 'failureReasonCode',
        'receiving-ip' => 'receivingIp',
        'receiving-mx-helo' => 'receivingMxHelo',
        'receiving-mx-hostname' => 'receivingMxHostname',
        'result-type' => 'resultType',
        'sending-mta-ip' => 'sendingMtaIp',
    ];

    /**
     * Why the document is not a TLS report DMARCo can read, or null when it is.
     */
    public static function problem(string $json): ?string
    {
        try {
            self::parse($json);

            return null;
        } catch (TlsReportException $e) {
            return $e->getMessage();
        }
    }

    /**
     * @throws TlsReportException
     */
    public static function parse(string $json): ParsedTlsReport
    {
        try {
            $document = json_decode(self::withoutBom($json), true, self::MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new TlsReportException('The JSON cannot be read: '.$e->getMessage().'.', previous: $e);
        }

        if (!is_array($document) || array_is_list($document)) {
            throw new TlsReportException('The JSON is not an object.');
        }

        $organizationName = self::requiredString($document, 'organization-name');
        $reportId = self::requiredString($document, 'report-id');

        $dateRange = $document['date-range'] ?? null;
        if (!is_array($dateRange)) {
            throw new TlsReportException('The report has no date-range.');
        }
        $begin = self::dateTime($dateRange, 'start-datetime');
        $end = self::dateTime($dateRange, 'end-datetime');
        if ($end < $begin) {
            throw new TlsReportException('The date-range ends before it starts.');
        }

        $policies = $document['policies'] ?? null;
        if (!is_array($policies) || !array_is_list($policies) || [] === $policies) {
            throw new TlsReportException('The report has no policies.');
        }

        return new ParsedTlsReport(
            organizationName: $organizationName,
            reportId: $reportId,
            contactInfo: self::optionalString($document, 'contact-info'),
            begin: $begin,
            end: $end,
            policies: array_map(self::policy(...), $policies),
        );
    }

    /**
     * @throws TlsReportException
     */
    private static function policy(mixed $entry): ParsedTlsPolicy
    {
        if (!is_array($entry) || !is_array($entry['policy'] ?? null) || !is_array($entry['summary'] ?? null)) {
            throw new TlsReportException('A policy has no policy or summary.');
        }
        $policy = $entry['policy'];
        $summary = $entry['summary'];

        $type = self::requiredString($policy, 'policy-type');
        if (mb_strlen($type) > self::MAX_POLICY_TYPE_LENGTH) {
            throw new TlsReportException('A policy-type is too long.');
        }

        $details = $entry['failure-details'] ?? [];
        if (!is_array($details) || !array_is_list($details)) {
            throw new TlsReportException('A policy\'s failure-details is not a list.');
        }

        return new ParsedTlsPolicy(
            type: $type,
            domain: strtolower(rtrim(self::requiredString($policy, 'policy-domain'), '.')),
            strings: self::stringList($policy['policy-string'] ?? []),
            mxHosts: self::stringList($policy['mx-host'] ?? []),
            successfulSessions: self::count($summary, 'total-successful-session-count'),
            failedSessions: self::count($summary, 'total-failure-session-count'),
            failureDetails: array_map(self::failureDetail(...), $details),
        );
    }

    /**
     * @return array<string, null|int|string>
     *
     * @throws TlsReportException
     */
    private static function failureDetail(mixed $detail): array
    {
        if (!is_array($detail)) {
            throw new TlsReportException('A failure detail is not an object.');
        }

        $result = ['failedSessionCount' => self::count($detail, 'failed-session-count')];
        foreach (self::FAILURE_FIELDS as $field => $key) {
            $result[$key] = self::optionalString($detail, $field);
        }
        ksort($result);

        return $result;
    }

    /**
     * @param array<array-key, mixed> $object
     *
     * @throws TlsReportException
     */
    private static function requiredString(array $object, string $field): string
    {
        $value = self::optionalString($object, $field);
        if (null === $value) {
            throw new TlsReportException(sprintf('The report has no %s.', $field));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $object
     */
    private static function optionalString(array $object, string $field): ?string
    {
        $value = $object[$field] ?? null;
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $value = trim((string) $value);

        return '' === $value ? null : mb_substr($value, 0, self::MAX_FIELD_LENGTH);
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];
        $strings = [];
        foreach ($values as $item) {
            if (is_string($item) && '' !== trim($item)) {
                $strings[] = mb_substr(trim($item), 0, self::MAX_FIELD_LENGTH);
            }
        }

        return $strings;
    }

    /**
     * @param array<array-key, mixed> $object
     *
     * @throws TlsReportException
     */
    private static function count(array $object, string $field): int
    {
        $value = $object[$field] ?? 0;
        if (is_string($value) && ctype_digit($value) && strlen($value) < 19) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 0) {
            throw new TlsReportException(sprintf('A %s is not a count.', $field));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $object
     *
     * @throws TlsReportException
     */
    private static function dateTime(array $object, string $field): \DateTimeImmutable
    {
        $value = $object[$field] ?? null;
        if (!is_string($value) || '' === trim($value)) {
            throw new TlsReportException(sprintf('The date-range has no %s.', $field));
        }

        try {
            return new \DateTimeImmutable(trim($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            throw new TlsReportException(sprintf('The %s is not a date.', $field), previous: $e);
        }
    }

    private static function withoutBom(string $json): string
    {
        return str_starts_with($json, "\xEF\xBB\xBF") ? substr($json, 3) : $json;
    }
}
