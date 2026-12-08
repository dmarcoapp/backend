<?php

declare(strict_types=1);

namespace App\DTO\Input\DMARC\ReportXML;

final readonly class Dkim
{
    public function __construct(
        private string $domain,
        private string $result,
        private ?string $selector,
        private ?string $humanResult = null,
    ) {}

    public function getDomain(): string
    {
        return $this->domain;
    }

    public function getResult(): string
    {
        return $this->result;
    }

    public function getSelector(): ?string
    {
        return $this->selector;
    }

    /**
     * The reporter's own words on the result, if it gave any.
     */
    public function getHumanResult(): ?string
    {
        return $this->humanResult;
    }
}
