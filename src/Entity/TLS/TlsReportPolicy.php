<?php

declare(strict_types=1);

namespace App\Entity\TLS;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * One policy of a TLS report: the MTA-STS or DANE policy the sender applied
 * to a domain, or none, with the sessions that succeeded and why the others
 * failed.
 */
#[ORM\Entity]
#[ORM\Index(name: 'idx_tls_report_policy_domain', fields: ['policyDomain'])]
class TlsReportPolicy
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\ManyToOne(inversedBy: 'policies')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private TlsReport $report;

    /** sts, tlsa or no-policy-found, as the report says. */
    #[ORM\Column(length: 32)]
    private string $policyType;

    #[ORM\Column(length: 255)]
    private string $policyDomain;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $policyStrings;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $mxHosts;

    #[ORM\Column(type: Types::BIGINT)]
    private int|string $successfulSessions;

    #[ORM\Column(type: Types::BIGINT)]
    private int|string $failedSessions;

    /**
     * @var list<array<string, null|int|string>>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $failureDetails;

    /**
     * @param list<string>                         $policyStrings
     * @param list<string>                         $mxHosts
     * @param list<array<string, null|int|string>> $failureDetails
     */
    public function __construct(
        TlsReport $report,
        string $policyType,
        string $policyDomain,
        array $policyStrings,
        array $mxHosts,
        int $successfulSessions,
        int $failedSessions,
        array $failureDetails,
    ) {
        $this->report = $report;
        $this->policyType = $policyType;
        $this->policyDomain = $policyDomain;
        $this->policyStrings = $policyStrings;
        $this->mxHosts = $mxHosts;
        $this->successfulSessions = $successfulSessions;
        $this->failedSessions = $failedSessions;
        $this->failureDetails = $failureDetails;
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getReport(): TlsReport
    {
        return $this->report;
    }

    public function getPolicyType(): string
    {
        return $this->policyType;
    }

    public function getPolicyDomain(): string
    {
        return $this->policyDomain;
    }

    /**
     * @return list<string>
     */
    public function getPolicyStrings(): array
    {
        return $this->policyStrings;
    }

    /**
     * @return list<string>
     */
    public function getMxHosts(): array
    {
        return $this->mxHosts;
    }

    public function getSuccessfulSessions(): int
    {
        return (int) $this->successfulSessions;
    }

    public function getFailedSessions(): int
    {
        return (int) $this->failedSessions;
    }

    /**
     * @return list<array<string, null|int|string>>
     */
    public function getFailureDetails(): array
    {
        return $this->failureDetails;
    }
}
