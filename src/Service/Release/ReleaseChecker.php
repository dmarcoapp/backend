<?php

declare(strict_types=1);

namespace App\Service\Release;

use App\Service\Platform\PlatformSettingsProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The version this backend runs, and the latest backend and dashboard
 * releases on GitHub. GitHub is asked at most once a day, and only while the
 * update check is on; a failed look is tried again after a few hours.
 */
final readonly class ReleaseChecker
{
    public const array REPOSITORIES = [
        'backend' => 'dmarcoapp/backend',
        'dashboard' => 'dmarcoapp/dashboard',
    ];
    public const string CACHE_KEY = 'release_checker_latest';

    private const int CHECKED_FOR = 86400;
    private const int FAILED_FOR = 21600;
    private const string VERSION_PATTERN = '/^\d+(\.\d+){0,2}$/';

    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheInterface $cache,
        private PlatformSettingsProvider $settings,
        private LoggerInterface $logger,
        #[Autowire(env: 'default::APP_VERSION')]
        private ?string $version,
    ) {}

    /**
     * The running version without a leading "v", or "dev" for a build that
     * was not made from a release.
     */
    public function currentVersion(): string
    {
        $version = ltrim(trim((string) $this->version), 'vV');

        return 1 === preg_match(self::VERSION_PATTERN, $version) ? $version : 'dev';
    }

    /**
     * The latest release of each component, null where it is not known, or
     * null altogether while the update check is off.
     *
     * @return null|array{backend: ?string, dashboard: ?string, checkedAt: string}
     */
    public function latest(): ?array
    {
        if (!$this->settings->isUpdateCheckEnabled()) {
            return null;
        }

        return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            $latest = [];
            foreach (self::REPOSITORIES as $component => $repository) {
                $latest[$component] = $this->fetch($repository);
            }

            $item->expiresAfter(in_array(null, $latest, true) ? self::FAILED_FOR : self::CHECKED_FOR);

            return [
                'backend' => $latest['backend'],
                'checkedAt' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DATE_ATOM),
                'dashboard' => $latest['dashboard'],
            ];
        });
    }

    /**
     * The latest backend release when it is newer than the running one, or
     * null when it is not, when either is unknown, or while the update check
     * is off. The dashboard ships with the same minor release, so the
     * backend's number stands for both.
     */
    public function availableUpdate(): ?string
    {
        $current = $this->currentVersion();
        $latest = ltrim(trim((string) ($this->latest()['backend'] ?? '')), 'vV');
        if ('dev' === $current || 1 !== preg_match(self::VERSION_PATTERN, $latest)) {
            return null;
        }

        return self::compare($latest, $current) > 0 ? $latest : null;
    }

    /**
     * Negative when a is older than b, positive when newer; "0.10" equals "0.10.0".
     */
    private static function compare(string $a, string $b): int
    {
        $left = array_map(intval(...), explode('.', $a));
        $right = array_map(intval(...), explode('.', $b));
        for ($i = 0; $i < max(\count($left), \count($right)); ++$i) {
            $difference = ($left[$i] ?? 0) <=> ($right[$i] ?? 0);
            if (0 !== $difference) {
                return $difference;
            }
        }

        return 0;
    }

    private function fetch(string $repository): ?string
    {
        try {
            $response = $this->httpClient->request('GET', 'https://api.github.com/repos/'.$repository.'/releases/latest', [
                'headers' => [
                    'Accept' => 'application/vnd.github+json',
                    'User-Agent' => 'DMARCo',
                    'X-GitHub-Api-Version' => '2022-11-28',
                ],
                'max_redirects' => 2,
                'timeout' => 5,
            ]);

            if (200 !== $response->getStatusCode()) {
                $this->logger->info('The update check got {status} from GitHub for {repository}.', [
                    'repository' => $repository,
                    'status' => $response->getStatusCode(),
                ]);

                return null;
            }

            $tag = $response->toArray(false)['tag_name'] ?? null;
        } catch (ExceptionInterface $exception) {
            $this->logger->info('The update check could not reach GitHub for {repository}: {message}', [
                'message' => $exception->getMessage(),
                'repository' => $repository,
            ]);

            return null;
        }

        if (!is_string($tag)) {
            return null;
        }

        $version = ltrim(trim($tag), 'vV');

        return 1 === preg_match(self::VERSION_PATTERN, $version) ? $version : null;
    }
}
