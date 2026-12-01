<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Enum\User\BlocklistEntryKind;
use App\Repository\User\BlocklistEntryRepository;

/**
 * A sender entry is matched against the address a report email comes from,
 * a domain entry against the domain a report is about. The two never mix.
 */
final readonly class BlocklistMatcher
{
    public function __construct(
        private BlocklistEntryRepository $blocklistEntryRepository,
    ) {}

    public function isBlocked(string $fromAddress): bool
    {
        return $this->matchesAny($fromAddress, BlocklistEntryKind::SENDER);
    }

    public function isDomainBlocked(string $domain): bool
    {
        return $this->matchesAny($domain, BlocklistEntryKind::DOMAIN);
    }

    public static function normalizeValue(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    private function matchesAny(string $value, BlocklistEntryKind $kind): bool
    {
        $normalizedValue = self::normalizeValue($value);
        if ('' === $normalizedValue) {
            return false;
        }

        foreach ($this->blocklistEntryRepository->getBlocklistEntries() as $entry) {
            if ($entry->getKind() !== $kind) {
                continue;
            }

            $normalizedPattern = self::normalizeValue($entry->getPattern());
            if ('' === $normalizedPattern) {
                continue;
            }

            $regex = $this->patternToRegex($normalizedPattern);
            if (1 === preg_match($regex, $normalizedValue)) {
                return true;
            }
        }

        return false;
    }

    private function patternToRegex(string $pattern): string
    {
        $escaped = preg_quote($pattern, '~');
        $regexBody = str_replace('\*', '.*', $escaped);

        return '~^'.$regexBody.'$~';
    }
}
