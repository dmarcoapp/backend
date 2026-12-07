<?php

declare(strict_types=1);

namespace App\DTO\Output\Platform;

final readonly class VersionApi
{
    public function __construct(
        /** The backend's version, or "dev" for a build not made from a release. */
        public string $version,
        public bool $updateCheckEnabled,
        /** The latest backend release on GitHub, null while it is not known. */
        public ?string $latestBackend = null,
        /** The latest dashboard release on GitHub, null while it is not known. */
        public ?string $latestDashboard = null,
        /** When GitHub was last asked, null while the update check is off. */
        public ?string $checkedAt = null,
    ) {}
}
