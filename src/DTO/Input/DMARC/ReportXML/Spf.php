<?php

declare(strict_types=1);

namespace App\DTO\Input\DMARC\ReportXML;

final readonly class Spf
{
    public function __construct(
        private string $domain,
        private string $result,
        private ?string $scope = null,
    ) {}

    public function getDomain(): string
    {
        return $this->domain;
    }

    public function getResult(): string
    {
        return $this->result;
    }

    /**
     * Which identity was checked: "mfrom" (the envelope sender) or "helo".
     * Null when the reporter did not say, which RFC 7489 reports never do.
     */
    public function getScope(): ?string
    {
        return $this->scope;
    }
}
