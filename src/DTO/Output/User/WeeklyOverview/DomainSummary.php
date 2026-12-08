<?php

declare(strict_types=1);

namespace App\DTO\Output\User\WeeklyOverview;

final readonly class DomainSummary
{
    private const array ENFORCING = ['quarantine', 'reject'];

    public function __construct(
        public string $domain,
        // Id of the domain's page in the dashboard, when DMARCo knows the domain.
        public ?string $domainId,
        // The p=, pct= and sp= policy published in the domain's latest report this week.
        public ?string $policy,
        public ?int $policyPercent,
        public ?string $subdomainPolicy,
        public bool $isNew,
        public bool $needsAttention,
        public TrafficTotals $traffic,
        // The same domain the period before, to compare with.
        public ?TrafficTotals $previousTraffic = null,
        // The policy of the latest report the period before, when it differs.
        public ?string $previousPolicy = null,
        public ?int $previousPolicyPercent = null,
        public ?string $previousSubdomainPolicy = null,
    ) {}

    /**
     * The published policy in short, such as "p=quarantine, pct=50, sp=none",
     * or null when no report stated it.
     */
    public function policyLabel(): ?string
    {
        return self::label($this->policy, $this->policyPercent, $this->subdomainPolicy);
    }

    /**
     * The policy of the period before in the same short form, when it
     * changed since; null when it did not or is not known.
     */
    public function previousPolicyLabel(): ?string
    {
        $previous = self::label($this->previousPolicy, $this->previousPolicyPercent, $this->previousSubdomainPolicy);

        return null === $previous || null === $this->policyLabel() || $previous === $this->policyLabel() ? null : $previous;
    }

    /**
     * Change in the pass rate against the period before, in percentage
     * points, or null when either period had no messages.
     */
    public function passRateChangePoints(): ?float
    {
        $current = $this->traffic->passRate();
        $previous = $this->previousTraffic?->passRate();
        if (null === $current || null === $previous) {
            return null;
        }

        return ($current - $previous) * 100;
    }

    /**
     * Whether the domain asks receivers to quarantine or reject all mail that
     * fails DMARC, its subdomains' included. Failing mail delivered anyway is
     * then the receiver's own call, such as for forwarded mail, and nothing
     * the owner can change.
     */
    public function isEnforced(): bool
    {
        return self::enforces($this->policy, $this->policyPercent, $this->subdomainPolicy);
    }

    public static function enforces(?string $policy, ?int $percent, ?string $subdomainPolicy): bool
    {
        return \in_array($policy, self::ENFORCING, true)
            && (null === $percent || $percent >= 100)
            && (null === $subdomainPolicy || \in_array($subdomainPolicy, self::ENFORCING, true));
    }

    /**
     * Whether the policy applies to only part of the failing mail (pct=).
     */
    public function coversPartOfMail(): bool
    {
        return \in_array($this->policy, self::ENFORCING, true)
            && null !== $this->policyPercent && $this->policyPercent < 100;
    }

    /**
     * Whether the policy enforces on the domain but not on its subdomains.
     */
    public function leavesSubdomainsOpen(): bool
    {
        return \in_array($this->policy, self::ENFORCING, true) && 'none' === $this->subdomainPolicy;
    }

    private static function label(?string $policy, ?int $percent, ?string $subdomainPolicy): ?string
    {
        if (null === $policy) {
            return null;
        }

        $label = 'p='.$policy;
        if (\in_array($policy, self::ENFORCING, true) && null !== $percent && $percent < 100) {
            $label .= ', pct='.$percent;
        }
        if (null !== $subdomainPolicy && $subdomainPolicy !== $policy) {
            $label .= ', sp='.$subdomainPolicy;
        }

        return $label;
    }
}
