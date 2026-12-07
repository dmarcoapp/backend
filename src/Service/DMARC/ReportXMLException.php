<?php

declare(strict_types=1);

namespace App\Service\DMARC;

/**
 * A report that cannot be read: not XML, a document type, or without the
 * parts that tell one report from another.
 */
final class ReportXMLException extends \RuntimeException {}
