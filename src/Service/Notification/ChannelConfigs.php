<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\Notification\NotificationChannel;
use App\Enum\Notification\NotificationChannelType;
use App\Service\Security\SecretBox;
use App\Service\Security\UnreadableSecretException;

/**
 * Reads, checks and stores the settings of notification channels. They are
 * kept encrypted, and only the parts that give nothing away are shown back.
 */
final readonly class ChannelConfigs
{
    public const string NTFY_DEFAULT_SERVER = 'https://ntfy.sh';

    private const array DISCORD_HOSTS = ['discord.com', 'discordapp.com', 'canary.discord.com', 'ptb.discord.com'];
    private const string NO_CONTROL_CHARACTERS = '/^[^\x00-\x1F\x7F]*$/u';

    // Which settings each type knows, and which of them are secret.
    private const array FIELDS = [
        'discord' => ['webhookUrl' => true],
        'email' => ['address' => false],
        'ntfy' => ['password' => true, 'serverUrl' => false, 'token' => true, 'topic' => false, 'username' => false],
        'webhook' => ['secret' => true, 'url' => true],
    ];

    public function __construct(
        private SecretBox $secretBox,
    ) {}

    /**
     * @return array<string, string>
     *
     * @throws UnreadableSecretException
     */
    public function read(NotificationChannel $channel): array
    {
        $encrypted = $channel->getEncryptedConfig();
        if ('' === $encrypted) {
            return [];
        }

        $decoded = json_decode($this->secretBox->decrypt($encrypted, $channel->configContext()), true);
        if (!is_array($decoded)) {
            throw new UnreadableSecretException('The stored channel settings are damaged.');
        }

        $config = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $config[$key] = $value;
            }
        }

        return $config;
    }

    public function isReadable(NotificationChannel $channel): bool
    {
        try {
            $this->read($channel);

            return true;
        } catch (\LogicException|UnreadableSecretException) {
            return false;
        }
    }

    /**
     * Whether storing settings for this type takes the encryption key.
     */
    public static function needsEncryption(NotificationChannelType $type): bool
    {
        return NotificationChannelType::EMAIL !== $type;
    }

    /**
     * Merges a change into the stored settings, checks the result, and stores
     * it. A field left out stays as it is; null or an empty string removes it.
     *
     * @param array<string, mixed> $changes
     *
     * @throws \InvalidArgumentException when the settings are incomplete or wrong
     */
    public function apply(NotificationChannel $channel, array $changes): void
    {
        $type = $channel->getType();
        $known = self::FIELDS[$type->value];

        try {
            $config = $this->read($channel);
        } catch (\LogicException|UnreadableSecretException) {
            // Settings that cannot be read anymore are entered anew.
            $config = [];
        }

        foreach ($changes as $key => $value) {
            if (!array_key_exists($key, $known)) {
                throw new \InvalidArgumentException(sprintf('A %s channel has no setting "%s".', $type->value, $key));
            }
            if (null !== $value && !is_string($value)) {
                throw new \InvalidArgumentException(sprintf('The setting "%s" must be text.', $key));
            }

            $value = null === $value ? '' : trim($value);
            if ('' === $value) {
                unset($config[$key]);

                continue;
            }
            if (mb_strlen($value) > 1024 || 1 !== preg_match(self::NO_CONTROL_CHARACTERS, $value)) {
                throw new \InvalidArgumentException(sprintf('The setting "%s" is too long or holds control characters.', $key));
            }
            $config[$key] = $value;
        }

        $config = $this->validate($type, $config);
        ksort($config);

        if ([] === $config) {
            $channel->setEncryptedConfig('');

            return;
        }

        $channel->setEncryptedConfig($this->secretBox->encrypt(
            json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $channel->configContext(),
        ));
    }

    /**
     * The settings as the API shows them: secrets only as whether they are
     * set, and addresses that work as passwords shortened.
     *
     * @return array<string, null|bool|string>
     */
    public function describe(NotificationChannel $channel): array
    {
        try {
            $config = $this->read($channel);
        } catch (\LogicException|UnreadableSecretException) {
            $config = [];
        }

        return match ($channel->getType()) {
            NotificationChannelType::EMAIL => [
                'address' => $config['address'] ?? null,
            ],
            NotificationChannelType::NTFY => [
                'hasPassword' => isset($config['password']),
                'hasToken' => isset($config['token']),
                'serverUrl' => $config['serverUrl'] ?? self::NTFY_DEFAULT_SERVER,
                'topic' => $config['topic'] ?? null,
                'username' => $config['username'] ?? null,
            ],
            NotificationChannelType::DISCORD => [
                'webhookUrl' => isset($config['webhookUrl']) ? self::maskDiscordUrl($config['webhookUrl']) : null,
            ],
            NotificationChannelType::WEBHOOK => [
                'hasSecret' => isset($config['secret']),
                'url' => isset($config['url']) ? self::maskUrl($config['url']) : null,
            ],
        };
    }

    /**
     * @param array<string, string> $config
     *
     * @return array<string, string>
     */
    private function validate(NotificationChannelType $type, array $config): array
    {
        switch ($type) {
            case NotificationChannelType::EMAIL:
                if (isset($config['address']) && false === filter_var($config['address'], FILTER_VALIDATE_EMAIL)) {
                    throw new \InvalidArgumentException('Enter a valid email address, or leave it empty for the account address.');
                }
                if (isset($config['address'])) {
                    $config['address'] = strtolower($config['address']);
                }

                return $config;

            case NotificationChannelType::NTFY:
                $config['serverUrl'] = rtrim($config['serverUrl'] ?? self::NTFY_DEFAULT_SERVER, '/');
                self::assertHttpUrl($config['serverUrl'], 'The ntfy server', allowPath: true);
                if (str_contains($config['serverUrl'], '?') || str_contains($config['serverUrl'], '#')) {
                    throw new \InvalidArgumentException('The ntfy server address cannot have a query or a fragment.');
                }
                if (!isset($config['topic']) || 1 !== preg_match('/^[A-Za-z0-9_-]{1,64}$/', $config['topic'])) {
                    throw new \InvalidArgumentException('An ntfy topic is 1 to 64 letters, digits, - or _.');
                }
                if (isset($config['token']) && (isset($config['username']) || isset($config['password']))) {
                    throw new \InvalidArgumentException('Sign in to ntfy with a token or with a username and password, not both.');
                }
                if (isset($config['username']) !== isset($config['password'])) {
                    throw new \InvalidArgumentException('An ntfy username needs a password, and a password a username.');
                }
                if (isset($config['username']) && str_contains($config['username'], ':')) {
                    throw new \InvalidArgumentException('An ntfy username cannot hold a colon.');
                }

                return $config;

            case NotificationChannelType::DISCORD:
                if (!isset($config['webhookUrl'])) {
                    throw new \InvalidArgumentException('Paste the webhook URL Discord gave in the channel\'s Integrations settings.');
                }
                $parts = parse_url($config['webhookUrl']);
                if (!is_array($parts)
                    || 'https' !== ($parts['scheme'] ?? null)
                    || !in_array(strtolower($parts['host'] ?? ''), self::DISCORD_HOSTS, true)
                    || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])
                    || 1 !== preg_match('#^/api(/v\d+)?/webhooks/\d+/[A-Za-z0-9_-]+$#', $parts['path'] ?? '')
                ) {
                    throw new \InvalidArgumentException('A Discord webhook URL looks like https://discord.com/api/webhooks/<id>/<token>.');
                }

                return $config;

            case NotificationChannelType::WEBHOOK:
                if (!isset($config['url'])) {
                    throw new \InvalidArgumentException('Enter the address the webhook is sent to.');
                }
                self::assertHttpUrl($config['url'], 'The webhook address', allowPath: true);

                return $config;
        }
    }

    private static function assertHttpUrl(string $url, string $what, bool $allowPath): void
    {
        $parts = parse_url($url);
        if (!is_array($parts)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || '' === ($parts['host'] ?? '')
            || isset($parts['user']) || isset($parts['pass'])
            || (!$allowPath && '' !== trim($parts['path'] ?? '', '/'))
        ) {
            throw new \InvalidArgumentException(sprintf('%s must be an http:// or https:// address, without a username or password in it.', $what));
        }
    }

    /**
     * The id part of a Discord webhook says which webhook it is; the token
     * after it is what lets anyone post.
     */
    private static function maskDiscordUrl(string $url): string
    {
        return (string) preg_replace('#(/webhooks/\d+/).+$#', '$1••••', $url);
    }

    /**
     * Webhook addresses often carry their secret in the path or the query
     * (Home Assistant, n8n, Slack), so only the server is shown.
     */
    private static function maskUrl(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '••••';
        }

        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $rest = ($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');

        return '' === trim($rest, '/') ? $origin : $origin.'/••••';
    }
}
