<?php

declare(strict_types=1);

namespace App\DTO\Input\Notification;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class SeenUpTo
{
    public function __construct(
        // The newest notification the operator had in front of them.
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $upTo = '',
    ) {}
}
