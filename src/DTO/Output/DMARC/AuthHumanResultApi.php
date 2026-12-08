<?php

declare(strict_types=1);

namespace App\DTO\Output\DMARC;

/**
 * The reporter's own words on one DKIM or SPF result.
 */
final class AuthHumanResultApi
{
    public function __construct(
        /** "dkim" or "spf" */
        public string $method,
        public string $domain,
        public string $text,
    ) {}
}
