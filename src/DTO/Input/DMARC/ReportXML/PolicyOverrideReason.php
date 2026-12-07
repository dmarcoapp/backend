<?php

declare(strict_types=1);

namespace App\DTO\Input\DMARC\ReportXML;

/**
 * Why the receiver did not apply the domain's policy as published, such as
 * "forwarded", "mailing_list" or "local_policy".
 */
final readonly class PolicyOverrideReason
{
    public function __construct(
        private string $type,
        private ?string $comment = null,
    ) {}

    public function getType(): string
    {
        return $this->type;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }
}
