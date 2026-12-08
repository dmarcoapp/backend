<?php

declare(strict_types=1);

namespace App\Helper;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What the CSV and JSON exports of the report lists share.
 */
final readonly class Export
{
    /**
     * A CSV cell. A value that a spreadsheet would run as a formula is
     * written with a leading apostrophe.
     */
    public static function csvCell(mixed $value): string
    {
        $cell = match (true) {
            null === $value => '',
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };

        return '' !== $cell && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$cell : $cell;
    }

    /**
     * A value as JSON and CSV carry it: enums by their value, dates in UTC.
     */
    public static function value(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            default => $value,
        };
    }

    /**
     * Writes the rows as CSV, the header first.
     *
     * @param resource                                                  $stream
     * @param list<string>                                              $columns
     * @param iterable<array<string, mixed>>                            $rows
     * @param null|\Closure(array<string, mixed>): array<string, mixed> $flatten turns what CSV cannot hold into text
     */
    public static function writeCsv($stream, array $columns, iterable $rows, ?\Closure $flatten = null): void
    {
        fputcsv($stream, $columns, escape: '');
        foreach ($rows as $row) {
            if (null !== $flatten) {
                $row = $flatten($row);
            }
            fputcsv($stream, array_map(self::csvCell(...), array_values($row)), escape: '');
        }
    }

    /**
     * Writes the rows as a JSON array, one row a line.
     *
     * @param resource                       $stream
     * @param iterable<array<string, mixed>> $rows
     */
    public static function writeJson($stream, iterable $rows): void
    {
        fwrite($stream, '[');
        $first = true;
        foreach ($rows as $row) {
            fwrite($stream, ($first ? "\n" : ",\n").json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $first = false;
        }
        fwrite($stream, $first ? "]\n" : "\n]\n");
    }

    /**
     * A download that writes the export as it is sent, or a 400 when the
     * format is neither csv nor json.
     *
     * @param \Closure(resource, string): void $write takes the stream and the format
     * @param string                           $name  the file name, without the date and the extension
     */
    public static function response(string $format, string $name, \Closure $write): Response
    {
        if (!in_array($format, ['csv', 'json'], true)) {
            return new JsonResponse(['message' => 'The format must be csv or json.'], Response::HTTP_BAD_REQUEST);
        }

        $response = new StreamedResponse(static function () use ($write, $format): void {
            $stream = fopen('php://output', 'w');
            if (false === $stream) {
                return;
            }
            $write($stream, $format);
            fclose($stream);
        });

        $filename = sprintf('%s-%s.%s', $name, gmdate('Y-m-d'), $format);
        $response->headers->set('Content-Type', 'csv' === $format ? 'text/csv; charset=utf-8' : 'application/json');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', $filename));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
