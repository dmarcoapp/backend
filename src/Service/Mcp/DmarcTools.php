<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\DTO\Input\Common\Pagination;
use App\DTO\Input\User\BlocklistEntryCreate;
use App\DTO\Output\DMARC\DomainApi;
use App\DTO\Output\DMARC\ReportApi;
use App\DTO\Output\DMARC\ReportRecordApi;
use App\DTO\Output\Intake\MailboxApi;
use App\DTO\Output\User\BlocklistEntryApi;
use App\Entity\DMARC\Domain;
use App\Entity\DMARC\Report;
use App\Entity\DMARC\ReportRecord;
use App\Entity\Intake\Mailbox;
use App\Entity\User\BlocklistEntry;
use App\Enum\Email\ReportSource;
use App\Enum\User\BlocklistEntryKind;
use App\Helper\Date;
use App\Message\DMARC\ProcessDomain;
use App\Message\Intake\PollMailbox;
use App\MessageHandler\DMARC\ProcessDomainHandler;
use App\Repository\DMARC\DomainRepository;
use App\Repository\DMARC\ReportRepository;
use App\Repository\Intake\MailboxRepository;
use App\Repository\User\BlocklistEntryRepository;
use App\Service\Platform\PlatformSettingsProvider;
use App\Service\User\BlocklistMatcher;
use App\Service\User\DashboardMetricsProvider;
use Mcp\Exception\ToolCallException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfonycasts\MicroMapper\MicroMapperInterface;

/**
 * What an AI assistant can do through the MCP endpoint. Most tools only
 * read; the few that change something are offered only to read_write tokens,
 * and none of them deletes reports or touches the settings. The answers are
 * the same DTOs the dashboard gets, normalized to plain arrays, so dates come
 * as RFC 3339 in UTC.
 *
 * The MCP SDK calls the public methods by name, from McpServerFactory.
 *
 * @psalm-api
 */
final readonly class DmarcTools
{
    public const array OVERVIEW_PERIODS = [7, 14, 30];
    public const int PAGE_SIZE = 25;
    public const int MAX_RECORDS = 200;
    public const int MAX_SENDER_DAYS = 90;
    public const int MAX_SENDERS = 50;

    private const array DOMAIN_STATUSES = ['all', 'active', 'inactive', 'misconfigured'];

    public function __construct(
        private DashboardMetricsProvider $dashboard,
        private DomainRepository $domains,
        private ReportRepository $reports,
        private MailboxRepository $mailboxes,
        private BlocklistEntryRepository $blocklist,
        private PlatformSettingsProvider $settings,
        private ProcessDomainHandler $processDomain,
        private MessageBusInterface $messageBus,
        private MicroMapperInterface $microMapper,
        private NormalizerInterface $normalizer,
        private ValidatorInterface $validator,
    ) {}

    /**
     * @param int $periodDays The period to sum up, in days: 7, 14 or 30
     *
     * @return array<string, mixed>
     */
    public function getOverview(int $periodDays = 7): array
    {
        if (!in_array($periodDays, self::OVERVIEW_PERIODS, true)) {
            throw new ToolCallException('periodDays must be 7, 14 or 30.');
        }

        return [
            'periodDays' => $periodDays,
            'displayTimezone' => $this->settings->displayTimezone(),
            'overview' => $this->normalize($this->dashboard->provide($periodDays)),
        ];
    }

    /**
     * @param string $status Which domains: all, active, inactive (gone from DNS) or misconfigured (DMARC record missing or wrong)
     * @param int    $page   The page of results, from 1
     *
     * @return array<string, mixed>
     */
    public function listDomains(string $status = 'all', int $page = 1): array
    {
        if (!in_array($status, self::DOMAIN_STATUSES, true)) {
            throw new ToolCallException(sprintf('status must be one of %s.', implode(', ', self::DOMAIN_STATUSES)));
        }

        // The domains are few, so they are filtered here rather than in SQL.
        $domains = array_values(array_filter(
            $this->domains->findBy([], ['domain' => 'ASC']),
            static fn (Domain $domain): bool => null !== $domain->getLastChecked() && match ($status) {
                'active' => null === $domain->getInactiveSince(),
                'inactive' => null !== $domain->getInactiveSince(),
                'misconfigured' => true !== $domain->isConfiguredCorrectly(),
                default => true,
            },
        ));

        $page = max(1, $page);
        $items = array_slice($domains, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);

        return [
            'items' => $this->normalize($this->microMapper->mapMultiple($items, DomainApi::class)),
            'page' => $page,
            'pageSize' => self::PAGE_SIZE,
            'total' => count($domains),
        ];
    }

    /**
     * @param string $domain The domain name, such as example.com
     *
     * @return array<string, mixed>
     */
    public function getDomain(string $domain): array
    {
        return $this->normalize($this->microMapper->map($this->findDomain($domain), DomainApi::class));
    }

    /**
     * @param ?string $domain   Only reports about this domain
     * @param ?string $from     Only reports that begin on or after this date, as YYYY-MM-DD
     * @param ?string $to       Only reports that end on or before this date, as YYYY-MM-DD
     * @param ?string $reporter Only reports from organizations whose name contains this text
     * @param ?string $source   Only reports that came in this way: mailbox, upload or webhook
     * @param int     $page     The page of results, from 1
     *
     * @return array<string, mixed>
     */
    public function searchReports(
        ?string $domain = null,
        ?string $from = null,
        ?string $to = null,
        ?string $reporter = null,
        ?string $source = null,
        int $page = 1,
    ): array {
        $filter = [];
        if (null !== $domain && '' !== trim($domain)) {
            $filter['eq:domain'] = $this->findDomain($domain)->getDomain();
        }
        if (null !== $from && '' !== $from) {
            $filter['gte:beginDate'] = self::date($from, 'from')->format('Y-m-d 00:00:00');
        }
        if (null !== $to && '' !== $to) {
            $filter['lte:endDate'] = self::date($to, 'to')->format('Y-m-d 23:59:59');
        }
        if (null !== $reporter && '' !== trim($reporter)) {
            $filter['contains:reportingOrganization'] = trim($reporter);
        }
        if (null !== $source && '' !== $source) {
            $filter['eq:email.source'] = (ReportSource::tryFrom($source) ?? throw new ToolCallException('source must be mailbox, upload or webhook.'))->value;
        }

        $pagination = new Pagination(page: max(1, $page), pageSize: self::PAGE_SIZE, filter: $filter, sort: ['beginDate' => 'desc']);
        if (count($this->validator->validate($pagination)) > 0) {
            throw new ToolCallException('The search is not valid.');
        }

        $paginator = $this->reports->getReportsPaginated($pagination);

        return [
            'items' => $this->normalize($this->microMapper->mapMultiple($paginator, ReportApi::class)),
            'page' => $pagination->page,
            'pageSize' => $pagination->pageSize,
            'total' => $paginator->count(),
        ];
    }

    /**
     * @param string $id             The report's id, from search_reports
     * @param bool   $includeRecords Whether to add the report's rows: one per sending IP address and result
     *
     * @return array<string, mixed>
     */
    public function getReport(string $id, bool $includeRecords = true): array
    {
        $report = Uuid::isValid($id) ? $this->reports->find(Uuid::fromString($id)) : null;
        if (!$report instanceof Report || true !== $report->isProcessed()) {
            throw new ToolCallException('There is no report with this id.');
        }

        $answer = ['report' => $this->normalize($this->microMapper->map($report, ReportApi::class))];
        if (!$includeRecords) {
            return $answer;
        }

        $records = $report->getRecords()->toArray();
        usort($records, static fn (ReportRecord $a, ReportRecord $b): int => ($b->getCount() ?? 0) <=> ($a->getCount() ?? 0));

        $answer['records'] = $this->normalize($this->microMapper->mapMultiple(array_slice($records, 0, self::MAX_RECORDS), ReportRecordApi::class));
        $answer['recordCount'] = count($records);
        $answer['recordsTruncated'] = count($records) > self::MAX_RECORDS;

        return $answer;
    }

    /**
     * @param string $domain The domain name, such as example.com
     * @param int    $days   How many days back to look, up to 90
     *
     * @return array<string, mixed>
     */
    public function listSenders(string $domain, int $days = 30): array
    {
        if ($days < 1 || $days > self::MAX_SENDER_DAYS) {
            throw new ToolCallException(sprintf('days must be between 1 and %d.', self::MAX_SENDER_DAYS));
        }

        $name = $this->findDomain($domain)->getDomain();

        return [
            'domain' => $name,
            'days' => $days,
            'senders' => $this->reports->getSendersForDomain($name, Date::createDatePeriod($days), self::MAX_SENDERS),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getIntakeStatus(): array
    {
        $mailboxes = array_map(
            fn (MailboxApi $mailbox): array => [
                'name' => $mailbox->name,
                'folder' => $mailbox->folder,
                'reportAddress' => $mailbox->reportAddress,
                'enabled' => $mailbox->enabled,
                'lastPolledAt' => $this->normalize($mailbox->lastPolledAt),
                'lastSuccessAt' => $this->normalize($mailbox->lastSuccessAt),
                'lastError' => $mailbox->lastError,
                'consecutiveFailures' => $mailbox->consecutiveFailures,
            ],
            $this->microMapper->mapMultiple($this->mailboxes->findAllByName(), MailboxApi::class),
        );

        return [
            'mailboxes' => $mailboxes,
            'apiIntakeEnabled' => $this->settings->isApiIntakeEnabled(),
            'uploadEndpointEnabled' => $this->settings->isUploadEndpointEnabled(),
            'webhookEnabled' => $this->settings->isWebhookEnabled(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listBlocklist(): array
    {
        return [
            'entries' => $this->normalize($this->microMapper->mapMultiple($this->blocklist->getBlocklistEntries(), BlocklistEntryApi::class)),
        ];
    }

    /**
     * @param string $domain The domain name, such as example.com
     *
     * @return array<string, mixed>
     */
    public function checkDomain(string $domain): array
    {
        $found = $this->findDomain($domain);

        $wait = $found->secondsUntilNextCheck();
        if ($wait > 0) {
            throw new ToolCallException(sprintf('The domain was checked less than a minute ago. Try again in %d seconds.', $wait));
        }

        ($this->processDomain)(new ProcessDomain((string) $found->getId()));

        return $this->normalize($this->microMapper->map($found, DomainApi::class));
    }

    /**
     * @param string  $pattern A sender address pattern such as *@reporter.example, or a domain pattern such as example.com or *.example.com
     * @param ?string $kind    sender (reports from matching senders are dropped) or domain (reports about matching domains are dropped). Left out, a pattern with an @ is a sender.
     *
     * @return array<string, mixed>
     */
    public function addBlocklistEntry(string $pattern, ?string $kind = null): array
    {
        $entryKind = null === $kind ? null : (BlocklistEntryKind::tryFrom($kind) ?? throw new ToolCallException('kind must be sender or domain.'));

        $violations = $this->validator->validate(new BlocklistEntryCreate($pattern, $entryKind));
        if (count($violations) > 0) {
            throw new ToolCallException((string) $violations->get(0)->getMessage());
        }

        $normalized = BlocklistMatcher::normalizeValue($pattern);
        if (null !== $this->blocklist->findOneBy(['pattern' => $normalized])) {
            throw new ToolCallException('The blocklist already has this pattern.');
        }

        $entry = new BlocklistEntry($normalized, $entryKind);
        $this->blocklist->save($entry);

        return $this->normalize($this->microMapper->map($entry, BlocklistEntryApi::class));
    }

    /**
     * @param string $pattern The pattern of the entry, as list_blocklist shows it
     *
     * @return array<string, mixed>
     */
    public function removeBlocklistEntry(string $pattern): array
    {
        $entry = $this->blocklist->findOneBy(['pattern' => BlocklistMatcher::normalizeValue($pattern)]);
        if (!$entry instanceof BlocklistEntry) {
            throw new ToolCallException('The blocklist has no such pattern.');
        }

        $this->blocklist->delete($entry);

        return ['removed' => $entry->getPattern()];
    }

    /**
     * @param string $mailbox The mailbox's name, as get_intake_status shows it
     *
     * @return array<string, mixed>
     */
    public function pollMailbox(string $mailbox): array
    {
        if ($this->settings->isLegacyMode()) {
            throw new ToolCallException('Mailboxes need APP_ENCRYPTION_KEY, which the installer generates.');
        }

        $found = $this->mailboxes->findOneBy(['name' => trim($mailbox)]);
        if (!$found instanceof Mailbox) {
            throw new ToolCallException('There is no mailbox with this name.');
        }

        $this->messageBus->dispatch(new PollMailbox($found->getId()->toRfc4122()));

        return ['mailbox' => $found->getName(), 'status' => 'queued'];
    }

    private function findDomain(string $domain): Domain
    {
        $found = $this->domains->findOneByName(trim($domain));
        if (!$found instanceof Domain || null === $found->getLastChecked()) {
            throw new ToolCallException('DMARCo has no such domain.');
        }

        return $found;
    }

    private static function date(string $value, string $name): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new ToolCallException(sprintf('%s must be a date as YYYY-MM-DD.', $name));
        }

        return $date;
    }

    private function normalize(mixed $value): mixed
    {
        return $this->normalizer->normalize($value, 'json', [
            'datetime_format' => \DateTimeInterface::RFC3339,
            'datetime_timezone' => 'UTC',
        ]);
    }
}
