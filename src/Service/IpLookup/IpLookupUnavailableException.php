<?php

declare(strict_types=1);

namespace App\Service\IpLookup;

/**
 * A lookup service could not answer for now: it cannot be reached, it timed
 * out, or it asked to be left alone for a while. Unlike an answer that knows
 * nothing about an address, this says nothing about the address, so it is
 * not kept.
 */
final class IpLookupUnavailableException extends \RuntimeException {}
