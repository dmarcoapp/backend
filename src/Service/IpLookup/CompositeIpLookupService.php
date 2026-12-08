<?php

declare(strict_types=1);

namespace App\Service\IpLookup;

use App\Service\Platform\PlatformSettingsProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final readonly class CompositeIpLookupService implements IpLookupInterface
{
    private const int CACHE_TTL = 4838400; // 8 weeks

    public function __construct(
        private IpWhoisLookupService $ipWhoisLookup,
        private RdapLookupService $rdapLookup,
        private CacheInterface $ipLookupCachePool,
        private PlatformSettingsProvider $settings,
        private SourceHostnameLookup $hostnameLookup,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    #[\Override]
    public function lookup(string $ip): array
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new \InvalidArgumentException('Invalid IP address');
        }

        // A lookup sends the address to ipwho.is, to the regional internet
        // registry that holds it, and to DNS for its name. Switched off,
        // nothing leaves the server and records keep the bare address.
        if (!$this->settings->ipLookupEnabled()) {
            return [
                'name' => null,
                'country' => null,
                'email' => [
                    'abuse' => null,
                    'tech' => null,
                ],
                'hostname' => null,
                'hostnameVerified' => false,
                'service' => null,
            ];
        }

        $cacheKey = 'ip_lookup_composite_'.md5($ip);

        $owner = $this->ipLookupCachePool->get($cacheKey, function (ItemInterface $item, bool &$save) use ($ip) {
            $item->expiresAfter(self::CACHE_TTL);

            // A service that cannot answer now leaves its part empty, and the
            // result is not kept, so the next report asks again.
            $whois = $this->ask($this->ipWhoisLookup, $ip, $save);
            $rdap = $this->ask($this->rdapLookup, $ip, $save);

            return [
                'name' => $whois['name'] ?? null,
                'country' => $whois['country'] ?? null,
                'email' => [
                    'abuse' => $rdap['email']['abuse'] ?? null,
                    'tech' => $rdap['email']['tech'] ?? null,
                ],
            ];
        });

        return [...$owner, ...$this->hostnameLookup->lookup($ip)];
    }

    /**
     * @return array<string, mixed>
     */
    private function ask(IpLookupInterface $service, string $ip, bool &$save): array
    {
        try {
            return $service->lookup($ip);
        } catch (IpLookupUnavailableException $e) {
            $save = false;
            $this->logger->warning('An IP lookup service could not answer.', [
                'error' => $e->getMessage(),
                'ip' => $ip,
            ]);

            return [];
        }
    }
}
