<?php

declare(strict_types=1);

namespace App\DTO\Output\User;

use App\Enum\User\BlocklistEntryKind;
use Symfony\Component\Uid\Uuid;

final class BlocklistEntryApi
{
    public Uuid $id;
    public ?string $pattern = null;

    /**
     * "sender" matches the address a report email comes from, "domain" the
     * domain a report is about.
     */
    public BlocklistEntryKind $kind = BlocklistEntryKind::SENDER;
    public ?\DateTimeInterface $createdAt = null;

    public function __construct(Uuid $id)
    {
        $this->id = $id;
    }
}
