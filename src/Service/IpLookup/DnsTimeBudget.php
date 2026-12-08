<?php

declare(strict_types=1);

namespace App\Service\IpLookup;

use Symfony\Contracts\Service\ResetInterface;

/**
 * How long reverse DNS may take while one report is processed. A query
 * waits as long as the system resolver does, so a report with many new
 * addresses could take minutes on a slow resolver. Once the budget is
 * spent, the remaining addresses go without a name, which the next report
 * from them asks for again. Without a budget started, DNS is always asked.
 */
final class DnsTimeBudget implements ResetInterface
{
    private ?float $deadline = null;

    /** @var \Closure(): float */
    private \Closure $now;

    /**
     * @param null|\Closure(): float $now seconds on a monotonic clock
     */
    public function __construct(?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): float => hrtime(true) / 1e9;
    }

    public function start(float $seconds): void
    {
        $this->deadline = ($this->now)() + $seconds;
    }

    public function exhausted(): bool
    {
        return null !== $this->deadline && ($this->now)() >= $this->deadline;
    }

    #[\Override]
    public function reset(): void
    {
        $this->deadline = null;
    }
}
