<?php

declare(strict_types=1);

namespace App\Service\Notification;

/**
 * A channel did not take a notification. Whether trying again can help is
 * the sender's call: a refused token stays refused, a busy server may not.
 */
final class ChannelDeliveryException extends \RuntimeException
{
    private const int MAX_MESSAGE_LENGTH = 500;

    public function __construct(
        string $message,
        public readonly bool $retryable = false,
        // Seconds the service asked to wait, when it said so.
        public readonly ?int $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(mb_substr(trim($message), 0, self::MAX_MESSAGE_LENGTH), 0, $previous);
    }
}
