<?php

declare(strict_types=1);

namespace App\DTO\Input\Notification;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A new channel, or a change to one, where a field left out stays as it is.
 */
final readonly class NotificationChannelInput
{
    public const string CREATE = 'create';

    /**
     * @param null|list<string>               $events
     * @param null|array<string, null|string> $config
     */
    public function __construct(
        #[Assert\NotBlank(groups: [self::CREATE])]
        #[Assert\Choice(choices: ['email', 'ntfy', 'discord', 'webhook'])]
        public ?string $type = null,
        #[Assert\NotBlank(groups: [self::CREATE])]
        #[Assert\Length(max: 100)]
        #[Assert\Regex(pattern: '/^[^\x00-\x1F\x7F]*$/u', message: 'Remove the control characters.')]
        public ?string $name = null,
        #[Assert\Type(type: 'bool')]
        public ?bool $enabled = null,
        // Account security events are not among them: no channel takes those.
        #[Assert\All([new Assert\Choice(choices: ['weekly_overview', 'mailbox_failing', 'mailbox_recovered', 'domain_inactive'])])]
        public ?array $events = null,
        #[OA\Property(
            description: 'email: address. ntfy: serverUrl, topic, and token or username and password. discord: webhookUrl. webhook: url, secret. Null or an empty string removes a setting.',
            type: 'object',
        )]
        #[Assert\Type(type: 'array')]
        public ?array $config = null,
    ) {}
}
