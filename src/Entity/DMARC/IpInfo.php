<?php

declare(strict_types=1);

namespace App\Entity\DMARC;

use App\Service\IpLookup\SendingServices;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Embeddable]
class IpInfo
{
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $orgName = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $orgCountry = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $orgAbuseEmail = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $orgTechEmail = null;

    /** The source's name in reverse DNS. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $hostname = null;

    /**
     * Whether the name resolves back to the source address. Nullable only
     * because a record without its source's details stores the embedded
     * columns as null.
     */
    #[ORM\Column(nullable: true, options: ['default' => false])]
    private ?bool $hostnameVerified = false;

    /**
     * The sending service the confirmed name belonged to when the record was
     * stored. Read getService() instead: it asks the current list. Only
     * Doctrine reads the property, which Psalm cannot see.
     *
     * @psalm-suppress UnusedProperty
     */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $service = null;

    public function getOrgName(): ?string
    {
        return $this->orgName;
    }

    public function setOrgName(?string $orgName): static
    {
        $this->orgName = $orgName;

        return $this;
    }

    public function getOrgCountry(): ?string
    {
        return $this->orgCountry;
    }

    public function setOrgCountry(?string $orgCountry): static
    {
        $this->orgCountry = $orgCountry;

        return $this;
    }

    public function getOrgAbuseEmail(): ?string
    {
        return $this->orgAbuseEmail;
    }

    public function setOrgAbuseEmail(?string $orgAbuseEmail): static
    {
        $this->orgAbuseEmail = $orgAbuseEmail;

        return $this;
    }

    public function getOrgTechEmail(): ?string
    {
        return $this->orgTechEmail;
    }

    public function setOrgTechEmail(?string $orgTechEmail): static
    {
        $this->orgTechEmail = $orgTechEmail;

        return $this;
    }

    public function getHostname(): ?string
    {
        return $this->hostname;
    }

    public function setHostname(?string $hostname): static
    {
        $this->hostname = $hostname;

        return $this;
    }

    public function isHostnameVerified(): bool
    {
        return true === $this->hostnameVerified;
    }

    public function setHostnameVerified(bool $hostnameVerified): static
    {
        $this->hostnameVerified = $hostnameVerified;

        return $this;
    }

    /**
     * The sending service the confirmed name belongs to, by the current list,
     * so that a record stored before the list knew its service shows it too.
     */
    public function getService(): ?string
    {
        return true === $this->hostnameVerified && null !== $this->hostname ? SendingServices::byHostname($this->hostname) : null;
    }

    public function setService(?string $service): static
    {
        $this->service = $service;

        return $this;
    }
}
