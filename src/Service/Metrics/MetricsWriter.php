<?php

declare(strict_types=1);

namespace App\Service\Metrics;

/**
 * Builds a page in the Prometheus text exposition format, version 0.0.4.
 */
final class MetricsWriter
{
    public const string CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

    /** @var list<string> */
    private array $lines = [];

    /**
     * @param list<array{array<string, string>, float|int}> $samples
     */
    public function gauge(string $name, string $help, array $samples): void
    {
        $this->lines[] = sprintf('# HELP %s %s', $name, self::escapeHelp($help));
        $this->lines[] = sprintf('# TYPE %s gauge', $name);
        foreach ($samples as [$labels, $value]) {
            $this->lines[] = $name.self::labels($labels).' '.(string) $value;
        }
    }

    public function toString(): string
    {
        return implode("\n", $this->lines)."\n";
    }

    /**
     * @param array<string, string> $labels
     */
    private static function labels(array $labels): string
    {
        if ([] === $labels) {
            return '';
        }

        $pairs = [];
        foreach ($labels as $name => $value) {
            $pairs[] = sprintf('%s="%s"', $name, str_replace(['\\', '"', "\n"], ['\\\\', '\"', '\n'], $value));
        }

        return '{'.implode(',', $pairs).'}';
    }

    private static function escapeHelp(string $help): string
    {
        return str_replace(['\\', "\n"], ['\\\\', '\n'], $help);
    }
}
