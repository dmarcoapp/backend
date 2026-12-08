<?php

declare(strict_types=1);

namespace App\Service\TLS;

/**
 * A TLS report as read from its JSON, before it is stored.
 */
final readonly class ParsedTlsReport
{
    /**
     * @param list<ParsedTlsPolicy> $policies
     */
    public function __construct(
        public string $organizationName,
        public string $reportId,
        public ?string $contactInfo,
        public \DateTimeImmutable $begin,
        public \DateTimeImmutable $end,
        public array $policies,
    ) {}
}
