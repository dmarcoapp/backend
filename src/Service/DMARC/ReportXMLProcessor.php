<?php

declare(strict_types=1);

namespace App\Service\DMARC;

use App\DTO\Input\DMARC\ReportXML\AuthResults;
use App\DTO\Input\DMARC\ReportXML\DateRange;
use App\DTO\Input\DMARC\ReportXML\Dkim;
use App\DTO\Input\DMARC\ReportXML\Feedback;
use App\DTO\Input\DMARC\ReportXML\Identifiers;
use App\DTO\Input\DMARC\ReportXML\PolicyEvaluated;
use App\DTO\Input\DMARC\ReportXML\PolicyOverrideReason;
use App\DTO\Input\DMARC\ReportXML\PolicyPublished;
use App\DTO\Input\DMARC\ReportXML\Record;
use App\DTO\Input\DMARC\ReportXML\ReportMetadata;
use App\DTO\Input\DMARC\ReportXML\Row;
use App\DTO\Input\DMARC\ReportXML\Spf;
use Psr\Log\LoggerInterface;

/**
 * Reads DMARC aggregate reports (RFC 7489 and RFC 9990).
 *
 * Reporters stray from the schemas in many small ways: a missing <adkim>,
 * an empty <auth_results>, elements in another order, vendor elements, an
 * RFC 9990 report without its namespace, upper-case result words. None of
 * that changes what the report says, so the reader takes elements by name
 * wherever they are, ignores what it does not know, and fills in what the
 * RFCs give a default for. XML with a flaw that leaves the report readable
 * is read with the parser's recovery. A report is refused only when it is
 * not XML, declares a document type, lacks what tells one report from
 * another (organization, report ID, date range, domain), or has a date
 * range no report can have. A record whose source IP or message count
 * cannot be read is left out, and the rest of the report is kept.
 */
final readonly class ReportXMLProcessor
{
    /** Report records store the count in a 32-bit column. */
    private const int MAX_COUNT = 2147483647;

    /** The longest date range a report may cover: a year and a day. */
    private const int MAX_SPAN_SECONDS = 366 * 86400;

    /**
     * How far ahead of this server's clock a report may begin, for a
     * reporter whose clock runs fast.
     */
    private const int MAX_FUTURE_SECONDS = 2 * 86400;

    public function __construct(
        private LoggerInterface $logger,
    ) {}

    public function validate(string $xmlContent): bool
    {
        return null === $this->problem($xmlContent);
    }

    /**
     * Why the report cannot be read, in words fit for the dashboard, or null
     * when it can.
     */
    public function problem(string $xmlContent): ?string
    {
        try {
            $this->read($xmlContent);

            return null;
        } catch (ReportXMLException $e) {
            $this->logger->error('DMARC report XML cannot be read.', [
                'reason' => $e->getMessage(),
            ]);

            return $e->getMessage();
        }
    }

    /**
     * @throws ReportXMLException
     */
    public function deserialize(string $xmlContent): Feedback
    {
        return $this->read($xmlContent);
    }

    /**
     * @throws ReportXMLException
     */
    private function read(string $xmlContent): Feedback
    {
        [$dom, $recovered] = $this->load($xmlContent);
        $root = $dom->documentElement;
        // A report some reporters wrap in an element of their own is the
        // same report.
        if ($root instanceof \DOMElement && 'feedback' !== $root->localName) {
            $root = $root->getElementsByTagNameNS('*', 'feedback')->item(0);
        }
        if (!$root instanceof \DOMElement) {
            throw new ReportXMLException('The root element is not <feedback>.');
        }

        $metadata = $this->readMetadata($this->child($root, 'report_metadata')
            ?? throw new ReportXMLException('The report has no <report_metadata>.'));
        $policy = $this->readPolicyPublished($this->child($root, 'policy_published')
            ?? throw new ReportXMLException('The report has no <policy_published>.'));

        $records = [];
        $skipped = 0;
        foreach ($this->children($root, 'record') as $recordElement) {
            $record = $this->readRecord($recordElement, $policy->getDomain());
            if (null === $record) {
                ++$skipped;

                continue;
            }
            $records[] = $record;
        }

        if ([] === $records) {
            throw new ReportXMLException(0 === $skipped
                ? 'The report has no records.'
                : 'None of the report\'s records has a readable source IP and count.');
        }

        if ($skipped > 0) {
            $this->logger->warning('Records without a readable source IP or count were left out of a report.', [
                'reportId' => $metadata->getReportId(),
                'skipped' => $skipped,
            ]);
        }

        return new Feedback(
            report_metadata: $metadata,
            policy_published: $policy,
            record: $records,
            recovered: $recovered,
        );
    }

    /**
     * The document, and whether the parser's recovery had to read it.
     *
     * @return array{\DOMDocument, bool}
     *
     * @throws ReportXMLException
     */
    private function load(string $xmlContent): array
    {
        // A report has no use for a document type, and one is how entity
        // expansion and external entities get in, so it ends the check before
        // any parser sees the document.
        if (1 === preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $xmlContent)) {
            throw new ReportXMLException('The report declares a document type.');
        }
        if ('' === trim($xmlContent)) {
            throw new ReportXMLException('The report is not well-formed XML.');
        }

        $dom = $this->parse($xmlContent, recover: false);
        $recovered = null === $dom;
        if (null === $dom) {
            // Some reporters send XML with a flaw that leaves what the report
            // says readable: a byte that is not UTF-8, an address in angle
            // brackets, an element left open at the end. The parser's
            // recovery reads such a report, and the checks that follow still
            // decide whether enough of it is there.
            $dom = $this->parse($this->repair($xmlContent), recover: true)
                ?? throw new ReportXMLException('The report is not well-formed XML.');
            $this->logger->info('A report that is not well-formed XML was read with the parser\'s recovery.');
        }
        if (null !== $dom->doctype) {
            throw new ReportXMLException('The report declares a document type.');
        }

        return [$dom, $recovered];
    }

    private function parse(string $xmlContent, bool $recover): ?\DOMDocument
    {
        $prevInternalErrors = libxml_use_internal_errors(true);
        $prevEntityLoader = libxml_get_external_entity_loader();

        try {
            if (!libxml_set_external_entity_loader(static fn () => null)) {
                throw new \LogicException('Could not switch off external entity loading.');
            }

            $dom = new \DOMDocument();
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            $dom->recover = $recover;
            $dom->preserveWhiteSpace = false;

            $options = LIBXML_NONET | LIBXML_COMPACT | ($recover ? LIBXML_RECOVER : 0);
            if (false === @$dom->loadXML($xmlContent, $options) || null === $dom->documentElement) {
                return null;
            }

            return $dom;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevInternalErrors);
            libxml_set_external_entity_loader($prevEntityLoader);
        }
    }

    /**
     * Mends what the parser's recovery would read wrong.
     */
    private function repair(string $xmlContent): string
    {
        // A byte that is not UTF-8, in a document that declares UTF-8 or no
        // encoding, which means UTF-8, becomes a question mark.
        $declared = preg_match('/^\s*<\?xml[^>]*encoding\s*=\s*["\']([^"\']+)/i', $xmlContent, $matches) ? strtolower($matches[1]) : 'utf-8';
        if (in_array($declared, ['utf-8', 'utf8'], true) && !mb_check_encoding($xmlContent, 'UTF-8')) {
            $xmlContent = mb_scrub($xmlContent, 'UTF-8');
        }

        // <email><dmarc@example.com></email>: an address written as in a
        // mail header.
        return (string) preg_replace('~<email>\s*<([^<>\s]+@[^<>\s]+)>\s*</email>~i', '<email>$1</email>', $xmlContent);
    }

    /**
     * @throws ReportXMLException
     */
    private function readMetadata(\DOMElement $metadata): ReportMetadata
    {
        $dateRange = $this->child($metadata, 'date_range');
        $begin = $this->integer($this->text($dateRange, 'begin'));
        $end = $this->integer($this->text($dateRange, 'end'));
        if (null === $begin || null === $end) {
            throw new ReportXMLException('The report has no readable <date_range>.');
        }
        $this->checkDateRange($begin, $end);

        // Some reporters leave <org_name> empty; the domain of their address
        // names them as well, and the same way in every copy of the report.
        $email = $this->text($metadata, 'email') ?? '';
        $emailDomain = str_contains($email, '@') ? strtolower(substr($email, strrpos($email, '@') + 1)) : '';

        return new ReportMetadata(
            org_name: $this->text($metadata, 'org_name')
                ?? ('' !== $emailDomain ? $emailDomain : throw new ReportXMLException('The report has no <org_name>.')),
            email: $email,
            extra_contact_info: $this->text($metadata, 'extra_contact_info'),
            report_id: $this->text($metadata, 'report_id')
                ?? throw new ReportXMLException('The report has no <report_id>.'),
            date_range: new DateRange(begin: $begin, end: $end),
            generator: $this->text($metadata, 'generator'),
            errors: array_values(array_filter(array_map(
                static fn (\DOMElement $element): string => trim($element->textContent),
                $this->children($metadata, 'error'),
            ), static fn (string $error): bool => '' !== $error)),
        );
    }

    /**
     * A date range no report can have: one that ends before it begins, lasts
     * longer than a year, or begins in the future. A timestamp in
     * milliseconds rather than seconds lands thousands of years ahead, and a
     * report dated there would never leave by retention.
     *
     * @throws ReportXMLException
     */
    private function checkDateRange(int $begin, int $end): void
    {
        if ($end < $begin) {
            throw new ReportXMLException('The report\'s date range ends before it begins.');
        }
        if ($end - $begin > self::MAX_SPAN_SECONDS) {
            throw new ReportXMLException('The report\'s date range is longer than a year.');
        }
        if ($begin > time() + self::MAX_FUTURE_SECONDS) {
            throw new ReportXMLException('The report\'s date range begins in the future.');
        }
    }

    /**
     * @throws ReportXMLException
     */
    private function readPolicyPublished(\DOMElement $policy): PolicyPublished
    {
        return new PolicyPublished(
            // Domain names are not case-sensitive; one spelling keeps one domain.
            domain: $this->word($policy, 'domain')
                ?? throw new ReportXMLException('The report has no policy <domain>.'),
            adkim: $this->word($policy, 'adkim'),
            aspf: $this->word($policy, 'aspf'),
            p: $this->word($policy, 'p'),
            sp: $this->word($policy, 'sp'),
            pct: $this->integer($this->text($policy, 'pct')),
            np: $this->word($policy, 'np'),
            testing: $this->word($policy, 'testing'),
            discovery_method: $this->word($policy, 'discovery_method'),
            fo: $this->text($policy, 'fo'),
        );
    }

    private function readRecord(\DOMElement $record, string $policyDomain): ?Record
    {
        $row = $this->child($record, 'row');
        $sourceIp = $this->sourceIp($this->text($row, 'source_ip'));
        $count = $this->integer($this->text($row, 'count'));
        if (null === $row || null === $sourceIp || null === $count || $count > self::MAX_COUNT) {
            return null;
        }

        // A record without its evaluation counts as not aligned and not acted on.
        $evaluated = $this->child($row, 'policy_evaluated');
        $reasons = [];
        foreach ($this->children($evaluated, 'reason') as $element) {
            $type = $this->word($element, 'type');
            $comment = $this->text($element, 'comment');
            // An empty <reason> says nothing; a comment alone is an "other".
            if (null !== $type || null !== $comment) {
                $reasons[] = new PolicyOverrideReason(type: $type ?? 'other', comment: $comment);
            }
        }
        $policyEvaluated = new PolicyEvaluated(
            disposition: $this->word($evaluated, 'disposition') ?? 'none',
            dkim: $this->word($evaluated, 'dkim') ?? 'fail',
            spf: $this->word($evaluated, 'spf') ?? 'fail',
            reasons: $reasons,
        );

        // Some reporters call the element <identities>.
        $identifiers = $this->child($record, 'identifiers') ?? $this->child($record, 'identities');

        $authResults = $this->child($record, 'auth_results');
        $dkim = [];
        foreach ($this->children($authResults, 'dkim') as $element) {
            $domain = $this->text($element, 'domain');
            if (null !== $domain) {
                $dkim[] = new Dkim(
                    domain: $domain,
                    result: $this->word($element, 'result') ?? 'none',
                    selector: $this->text($element, 'selector'),
                    humanResult: $this->text($element, 'human_result'),
                );
            }
        }
        $spf = [];
        foreach ($this->children($authResults, 'spf') as $element) {
            $domain = $this->text($element, 'domain');
            if (null !== $domain) {
                $spf[] = new Spf(
                    domain: $domain,
                    result: $this->spfResult($this->word($element, 'result')),
                    scope: $this->word($element, 'scope'),
                    humanResult: $this->text($element, 'human_result'),
                );
            }
        }

        return new Record(
            row: new Row(source_ip: $sourceIp, count: $count, policy_evaluated: $policyEvaluated),
            identifiers: new Identifiers(
                header_from: $this->word($identifiers, 'header_from') ?? $policyDomain,
                envelope_from: $this->word($identifiers, 'envelope_from'),
                envelope_to: $this->word($identifiers, 'envelope_to'),
            ),
            auth_results: new AuthResults(dkim: $dkim, spf: $spf),
        );
    }

    /**
     * RFC 7489 notes that SPF's TempError is commonly reported as "unknown"
     * and PermError as "error".
     */
    private function spfResult(?string $result): string
    {
        return match ($result) {
            null => 'none',
            'unknown' => 'temperror',
            'error' => 'permerror',
            default => $result,
        };
    }

    private function sourceIp(?string $value): ?string
    {
        if (null === $value) {
            return null;
        }

        // An IPv6 zone ID ("fe80::1%eth0") names the reporter's interface,
        // not the sender.
        $ip = explode('%', $value, 2)[0];

        return false === filter_var($ip, FILTER_VALIDATE_IP) ? null : $ip;
    }

    private function integer(?string $value): ?int
    {
        if (null === $value || 1 !== preg_match('/^\+?(\d{1,18})(?:\.0*)?$/', $value, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * The lower-cased text of a child, for the RFCs' result and policy words.
     */
    private function word(?\DOMElement $parent, string $name): ?string
    {
        $text = $this->text($parent, $name);

        return null === $text ? null : strtolower($text);
    }

    /**
     * The trimmed text of the first child with this name, null when it is
     * missing or empty.
     */
    private function text(?\DOMElement $parent, string $name): ?string
    {
        $text = trim($this->child($parent, $name)?->textContent ?? '');

        return '' === $text ? null : $text;
    }

    private function child(?\DOMElement $parent, string $name): ?\DOMElement
    {
        return $this->children($parent, $name)[0] ?? null;
    }

    /**
     * Child elements by local name, so a namespace, or none, reads the same.
     *
     * @return list<\DOMElement>
     */
    private function children(?\DOMElement $parent, string $name): array
    {
        if (null === $parent) {
            return [];
        }

        $children = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement && $name === $node->localName) {
                $children[] = $node;
            }
        }

        return $children;
    }
}
