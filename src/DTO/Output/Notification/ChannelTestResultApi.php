<?php

declare(strict_types=1);

namespace App\DTO\Output\Notification;

final readonly class ChannelTestResultApi
{
    public function __construct(
        public bool $ok,
        public ?string $error,
    ) {}
}
