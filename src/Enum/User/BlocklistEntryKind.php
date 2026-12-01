<?php

declare(strict_types=1);

namespace App\Enum\User;

enum BlocklistEntryKind: string
{
    // Matches the address a report email comes from.
    case SENDER = 'sender';

    // Matches the domain a report is about.
    case DOMAIN = 'domain';

    /**
     * Only a sender pattern has an "@", so the pattern tells the kind of an
     * entry that was saved before entries had one.
     */
    public static function ofPattern(string $pattern): self
    {
        return str_contains($pattern, '@') ? self::SENDER : self::DOMAIN;
    }
}
