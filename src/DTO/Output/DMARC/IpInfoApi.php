<?php

declare(strict_types=1);

namespace App\DTO\Output\DMARC;

final class IpInfoApi
{
    public ?string $orgName = null;

    public ?string $orgCountry = null;

    public ?string $orgAbuseEmail = null;

    public ?string $orgTechEmail = null;

    /** The source's name in reverse DNS. */
    public ?string $hostname = null;

    /** Whether the name resolves back to the source address, so it can be trusted. */
    public bool $hostnameVerified = false;

    /** The sending service a confirmed name belongs to. */
    public ?string $service = null;
}
