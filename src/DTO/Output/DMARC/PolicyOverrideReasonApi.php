<?php

declare(strict_types=1);

namespace App\DTO\Output\DMARC;

final class PolicyOverrideReasonApi
{
    public function __construct(
        public string $type,
        public ?string $comment = null,
    ) {}
}
