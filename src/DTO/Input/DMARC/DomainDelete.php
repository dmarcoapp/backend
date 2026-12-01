<?php

declare(strict_types=1);

namespace App\DTO\Input\DMARC;

final readonly class DomainDelete
{
    public function __construct(
        // Also put the domain on the blocklist, so its reports stay out.
        public bool $blocklist = false,
    ) {}
}
