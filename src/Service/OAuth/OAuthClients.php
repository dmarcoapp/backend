<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Entity\OAuth\OAuthClient;
use App\Repository\OAuth\OAuthClientRepository;
use Symfony\Component\String\ByteString;

/**
 * Registers apps (RFC 7591) and decides which addresses a code may be sent
 * to. Registration is open, as MCP clients expect, because a registered app
 * can do nothing until the operator allows it.
 */
final readonly class OAuthClients
{
    private const int MAX_REDIRECT_URIS = 10;
    private const int MAX_REDIRECT_URI_LENGTH = 2000;
    private const int MAX_NAME_LENGTH = 100;
    private const string UNNAMED = 'Unnamed app';

    // Apps register again for every new connection, so the ones never
    // allowed, or disconnected, are removed after a day.
    private const string UNUSED_CLIENT_CUTOFF = '-1 day';

    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    public function __construct(
        private OAuthClientRepository $repository,
    ) {}

    /**
     * @param array<array-key, mixed> $metadata the client metadata the app sent
     *
     * @throws OAuthException
     */
    public function register(array $metadata): OAuthClient
    {
        $redirectUris = self::stringList($metadata['redirect_uris'] ?? null);
        if (null === $redirectUris || [] === $redirectUris || count($redirectUris) > self::MAX_REDIRECT_URIS) {
            throw new OAuthException('invalid_redirect_uri', sprintf('redirect_uris must list 1 to %d addresses.', self::MAX_REDIRECT_URIS));
        }
        foreach ($redirectUris as $uri) {
            if (!self::isAcceptableRedirectUri($uri)) {
                throw new OAuthException('invalid_redirect_uri', sprintf('DMARCo does not send codes to %s. It needs https with a domain name in ASCII (punycode for an international one), or http on localhost, and no fragment.', $uri));
            }
        }

        $grantTypes = self::stringList($metadata['grant_types'] ?? ['authorization_code']);
        if (null === $grantTypes || !in_array('authorization_code', $grantTypes, true) || [] !== array_diff($grantTypes, ['authorization_code', 'refresh_token'])) {
            throw new OAuthException('invalid_client_metadata', 'grant_types may only be authorization_code and refresh_token.');
        }

        $responseTypes = self::stringList($metadata['response_types'] ?? ['code']);
        if (null === $responseTypes || ['code'] !== array_values(array_unique($responseTypes))) {
            throw new OAuthException('invalid_client_metadata', 'response_types may only be code.');
        }

        $name = is_string($metadata['client_name'] ?? null) ? self::cleanName($metadata['client_name']) : '';

        $this->repository->deleteUnusedRegisteredBefore(new \DateTimeImmutable(self::UNUSED_CLIENT_CUTOFF, new \DateTimeZone('UTC')));

        $client = new OAuthClient(
            ByteString::fromRandom(32, 'abcdefghijklmnopqrstuvwxyz0123456789')->toString(),
            '' === $name ? self::UNNAMED : $name,
            array_values(array_unique($redirectUris)),
        );
        $this->repository->save($client);

        return $client;
    }

    /**
     * The address a code goes to: the one the request names, if the app
     * registered it, or the only one it registered. A loopback address
     * matches on any port (RFC 8252), since native apps pick a free one.
     */
    public function redirectUriFor(OAuthClient $client, ?string $requested): ?string
    {
        $registered = $client->getRedirectUris();
        if (null === $requested) {
            return 1 === count($registered) ? $registered[0] : null;
        }
        if (!self::isAcceptableRedirectUri($requested)) {
            return null;
        }

        foreach ($registered as $uri) {
            if ($uri === $requested || self::isSameLoopbackAddress($uri, $requested)) {
                return $requested;
            }
        }

        return null;
    }

    /**
     * What the operator is shown of an address: its host.
     */
    public static function displayHost(string $uri): string
    {
        $host = parse_url($uri, PHP_URL_HOST);

        return is_string($host) ? $host : $uri;
    }

    /**
     * The operator decides by the host shown, so it has to be the host the
     * browser goes to. PHP and browsers read some addresses differently (a
     * backslash is a slash to a browser) and a look-alike letter from another
     * alphabet reads as the real one, so only plain ASCII is taken: an
     * international domain comes as punycode, which shows what it is. Codes
     * go only over https, or over http to the operator's own computer, never
     * to an app's own scheme, which could start any program.
     */
    private static function isAcceptableRedirectUri(string $uri): bool
    {
        if (strlen($uri) > self::MAX_REDIRECT_URI_LENGTH || 1 !== preg_match('/^[\x21-\x7E]+$/D', $uri) || str_contains($uri, '\\')) {
            return false;
        }

        $parts = parse_url($uri);
        if (false === $parts || !isset($parts['scheme'], $parts['host']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower($parts['host']);

        return match (strtolower($parts['scheme'])) {
            'https' => false !== filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME),
            'http' => in_array($host, self::LOOPBACK_HOSTS, true),
            default => false,
        };
    }

    private static function isSameLoopbackAddress(string $registered, string $requested): bool
    {
        $a = parse_url($registered);
        $b = parse_url($requested);
        if (false === $a || false === $b || 'http' !== strtolower($a['scheme'] ?? '') || 'http' !== strtolower($b['scheme'] ?? '')) {
            return false;
        }

        $host = strtolower($a['host'] ?? '');

        return in_array($host, self::LOOPBACK_HOSTS, true)
            && $host === strtolower($b['host'] ?? '')
            && ($a['path'] ?? '') === ($b['path'] ?? '')
            && ($a['query'] ?? null) === ($b['query'] ?? null)
            && !isset($b['user'])
            && !isset($b['fragment']);
    }

    private static function cleanName(string $name): string
    {
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $name));

        return mb_substr($clean, 0, self::MAX_NAME_LENGTH);
    }

    /**
     * @return null|list<string>
     */
    private static function stringList(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }

        $strings = array_values(array_filter($value, is_string(...)));

        return count($strings) === count($value) ? $strings : null;
    }
}
