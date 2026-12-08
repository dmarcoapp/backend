<?php

declare(strict_types=1);

namespace App\Service\Metrics;

use App\Repository\Platform\PlatformSettingsRepository;
use App\Service\Platform\PlatformSettingsProvider;
use Symfony\Component\String\ByteString;

/**
 * The bearer token Prometheus scrapes the metrics endpoint with. There is one
 * at a time: making a new one replaces the old. Only a hash is stored.
 */
final readonly class MetricsToken
{
    public const string PREFIX = 'dmarco_metrics_';

    private const int SECRET_LENGTH = 40;

    public function __construct(
        private PlatformSettingsProvider $settings,
        private PlatformSettingsRepository $repository,
    ) {}

    /**
     * @return string the token, to show once
     */
    public function create(): string
    {
        $secret = ByteString::fromRandom(self::SECRET_LENGTH)->toString();
        $settings = $this->settings->settings()->setMetricsTokenHash(hash('sha256', $secret));
        $this->repository->save($settings);

        return self::PREFIX.$secret;
    }

    public function revoke(): void
    {
        $this->repository->save($this->settings->settings()->setMetricsTokenHash(null));
    }

    /**
     * Whether an Authorization header carries the current token.
     */
    public function isValid(?string $authorization): bool
    {
        $hash = $this->settings->settings()->getMetricsTokenHash();
        $pattern = sprintf('/^Bearer\s+%s([A-Za-z0-9]{%d})$/D', self::PREFIX, self::SECRET_LENGTH);
        if (null === $hash || null === $authorization || 1 !== preg_match($pattern, trim($authorization), $matches)) {
            return false;
        }

        return hash_equals($hash, hash('sha256', $matches[1]));
    }
}
