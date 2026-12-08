<?php

declare(strict_types=1);

namespace App\Service\TLS;

final readonly class ParsedTlsPolicy
{
    /**
     * @param list<string>                         $strings
     * @param list<string>                         $mxHosts
     * @param list<array<string, null|int|string>> $failureDetails
     */
    public function __construct(
        public string $type,
        public string $domain,
        public array $strings,
        public array $mxHosts,
        public int $successfulSessions,
        public int $failedSessions,
        public array $failureDetails,
    ) {}
}
