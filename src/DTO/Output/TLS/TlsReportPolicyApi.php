<?php

declare(strict_types=1);

namespace App\DTO\Output\TLS;

final readonly class TlsReportPolicyApi
{
    /**
     * @param list<string>                         $policyStrings
     * @param list<string>                         $mxHosts
     * @param list<array<string, null|int|string>> $failureDetails
     */
    public function __construct(
        public string $policyType,
        public string $policyDomain,
        public array $policyStrings,
        public array $mxHosts,
        public int $successfulSessions,
        public int $failedSessions,
        public array $failureDetails,
    ) {}
}
