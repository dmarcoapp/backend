<?php

declare(strict_types=1);

namespace App\Service\IpLookup;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The name a source address has in reverse DNS, and whether that name is
 * confirmed: the owner of an address can set its reverse DNS to any name,
 * so a name counts only when it also resolves back to the address
 * (forward-confirmed reverse DNS). A confirmed name also tells the sending
 * service, when it is one of the known ones.
 */
final readonly class SourceHostnameLookup
{
    private const int CACHE_TTL = 604800; // 1 week

    /** A reverse DNS answer with more names than this is not looked into. */
    private const int MAX_NAMES = 5;

    /** @var \Closure(string, int): (array<array-key, mixed>|false) */
    private \Closure $query;

    /**
     * @param null|\Closure(string, int): (array<array-key, mixed>|false) $query asks DNS, as dns_get_record() does
     */
    public function __construct(
        private CacheInterface $ipLookupCachePool,
        ?\Closure $query = null,
        private DnsTimeBudget $budget = new DnsTimeBudget(),
    ) {
        // dns_get_record() warns as well as returning false when the lookup fails.
        $this->query = $query ?? static fn (string $name, int $type): array|false => @dns_get_record($name, $type);
    }

    /**
     * @return array{hostname: null|string, hostnameVerified: bool, service: null|string}
     */
    public function lookup(string $ip): array
    {
        $packed = @inet_pton($ip);
        if (false === $packed) {
            throw new \InvalidArgumentException('Invalid IP address');
        }

        /** @var array{hostname: null|string, hostnameVerified: bool} $found */
        $found = $this->ipLookupCachePool->get('source_hostname_'.bin2hex($packed), function (ItemInterface $item, bool &$save) use ($packed): array {
            $item->expiresAfter(self::CACHE_TTL);

            $answer = $this->ask(self::reverseName($packed), DNS_PTR);
            if (false === $answer) {
                // The resolver could not answer now; the next report asks again.
                $save = false;

                return self::result(null, false);
            }

            $names = [];
            foreach ($answer as $record) {
                $name = is_array($record) && is_string($record['target'] ?? null) ? self::hostname($record['target']) : null;
                if (null !== $name && !in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
            if ([] === $names || count($names) > self::MAX_NAMES) {
                return self::result(null, false);
            }

            foreach ($names as $name) {
                $confirmed = $this->resolvesTo($name, $packed);
                if (null === $confirmed) {
                    $save = false;
                }
                if (true === $confirmed) {
                    return self::result($name, true);
                }
            }

            return self::result($names[0], false);
        });

        // The service comes from the current list, not the cached answer.
        return [
            'hostname' => $found['hostname'],
            'hostnameVerified' => $found['hostnameVerified'],
            'service' => $found['hostnameVerified'] && null !== $found['hostname'] ? SendingServices::byHostname($found['hostname']) : null,
        ];
    }

    /**
     * Whether the name resolves to the address; null when DNS could not say.
     */
    private function resolvesTo(string $name, string $packed): ?bool
    {
        $ipv4 = 4 === strlen($packed);
        $answer = $this->ask($name, $ipv4 ? DNS_A : DNS_AAAA);
        if (false === $answer) {
            return null;
        }

        foreach ($answer as $record) {
            $address = is_array($record) ? ($record[$ipv4 ? 'ip' : 'ipv6'] ?? null) : null;
            if (is_string($address) && @inet_pton($address) === $packed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Asks DNS, unless the time for it is spent, which counts as no answer.
     *
     * @return array<array-key, mixed>|false
     */
    private function ask(string $name, int $type): array|false
    {
        return $this->budget->exhausted() ? false : ($this->query)($name, $type);
    }

    /**
     * @return array{hostname: null|string, hostnameVerified: bool}
     */
    private static function result(?string $hostname, bool $verified): array
    {
        return ['hostname' => $hostname, 'hostnameVerified' => $verified];
    }

    private static function hostname(string $target): ?string
    {
        $name = strtolower(rtrim(trim($target), '.'));
        if ('' === $name || strlen($name) > 253 || !str_contains($name, '.')) {
            return null;
        }

        return false === filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ? null : $name;
    }

    /**
     * The in-addr.arpa or ip6.arpa name of an address.
     */
    private static function reverseName(string $packed): string
    {
        if (4 === strlen($packed)) {
            return implode('.', array_reverse(array_map('ord', str_split($packed)))).'.in-addr.arpa';
        }

        return implode('.', array_reverse(str_split(bin2hex($packed)))).'.ip6.arpa';
    }
}
