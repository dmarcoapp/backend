<?php

declare(strict_types=1);

namespace App\Tests\Service\Metrics;

use App\Service\Metrics\MetricsWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(MetricsWriter::class)]
final class MetricsWriterTest extends TestCase
{
    public function testWritesGaugesWithEscapedLabels(): void
    {
        $writer = new MetricsWriter();
        $writer->gauge('dmarco_example', "Help with a\nline break.", [
            [[], 3],
            [['mailbox' => "Quote \" and \\ and\nnew line"], 1],
        ]);
        $writer->gauge('dmarco_empty', 'No samples.', []);

        self::assertSame(<<<'TEXT'
# HELP dmarco_example Help with a\nline break.
# TYPE dmarco_example gauge
dmarco_example 3
dmarco_example{mailbox="Quote \" and \\ and\nnew line"} 1
# HELP dmarco_empty No samples.
# TYPE dmarco_empty gauge

TEXT, $writer->toString());
    }
}
