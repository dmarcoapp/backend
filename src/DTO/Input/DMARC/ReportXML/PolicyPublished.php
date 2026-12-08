<?php

declare(strict_types=1);

namespace App\DTO\Input\DMARC\ReportXML;

final readonly class PolicyPublished
{
    public function __construct(
        private string $domain,
        private ?string $adkim,
        private ?string $aspf,
        private ?string $p,
        private ?string $sp,
        private ?int $pct,
        private ?string $np,
        private ?string $testing = null,
        private ?string $discovery_method = null,
        private ?string $fo = null,
    ) {}

    public function getDomain(): string
    {
        return $this->domain;
    }

    public function getAdkim(): ?string
    {
        return $this->adkim;
    }

    public function getAspf(): ?string
    {
        return $this->aspf;
    }

    public function getP(): ?string
    {
        return $this->p;
    }

    public function getSp(): ?string
    {
        return $this->sp;
    }

    public function getPct(): ?int
    {
        return $this->pct;
    }

    public function getNp(): ?string
    {
        return $this->np;
    }

    /**
     * RFC 9990: "y" when the domain's policy is in test mode (t=y), "n" when not.
     */
    public function getTesting(): ?string
    {
        return $this->testing;
    }

    /**
     * RFC 9990: how the receiver found the policy, "psl" or "treewalk".
     */
    public function getDiscoveryMethod(): ?string
    {
        return $this->discovery_method;
    }

    /**
     * The failure reporting options the domain published (fo=).
     */
    public function getFo(): ?string
    {
        return $this->fo;
    }
}
