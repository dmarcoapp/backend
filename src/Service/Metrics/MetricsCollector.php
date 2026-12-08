<?php

declare(strict_types=1);

namespace App\Service\Metrics;

use App\Entity\DMARC\Domain;
use App\Repository\DMARC\DomainRepository;
use App\Repository\DMARC\FailureReportRepository;
use App\Repository\DMARC\ReportRepository;
use App\Repository\Intake\MailboxRepository;
use App\Repository\TLS\TlsReportRepository;
use App\Service\Intake\IntakeStatus;
use App\Service\Platform\PlatformSettingsProvider;
use App\Service\Release\ReleaseChecker;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

/**
 * Writes what DMARCo knows in the Prometheus text format (version 0.0.4).
 *
 * Reports are stored for a while and then deleted, so their numbers are
 * gauges over a window, never counters: the last seven full days, UTC, by
 * the day a report begins. Today is left out, because its reports arrive
 * tomorrow. A few also come for yesterday alone, which an alert notices a
 * day after a change rather than a week.
 */
final readonly class MetricsCollector
{
    public const int WINDOW_DAYS = 7;

    private const array QUEUES = ['async', 'async_low', 'failed'];

    public function __construct(
        private ReportRepository $reportRepository,
        private TlsReportRepository $tlsReportRepository,
        private FailureReportRepository $failureReportRepository,
        private MailboxRepository $mailboxRepository,
        private EntityManagerInterface $entityManager,
        private ReleaseChecker $releaseChecker,
        private IntakeStatus $intakeStatus,
        private DomainRepository $domainRepository,
        private PlatformSettingsProvider $settings,
        private LoggerInterface $logger,
        #[AutowireLocator([
            'async' => new Autowire(service: 'messenger.transport.async'),
            'async_low' => new Autowire(service: 'messenger.transport.async_low'),
            'failed' => new Autowire(service: 'messenger.transport.failed'),
        ])]
        private ContainerInterface $transports,
    ) {}

    public function collect(\DateTimeImmutable $now): string
    {
        $end = $now->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $start = $end->modify(sprintf('-%d days', self::WINDOW_DAYS));

        $output = new MetricsWriter();

        $output->gauge('dmarco_info', 'The running backend version.', [[['version' => $this->releaseChecker->currentVersion()], 1]]);
        if ($this->settings->isUpdateCheckEnabled()) {
            $update = $this->releaseChecker->availableUpdate();
            $output->gauge(
                'dmarco_update_available',
                'Whether a newer DMARCo release is out, as the daily update check found.',
                [null === $update ? [[], 0] : [['latest_version' => $update], 1]],
            );
        }
        $output->gauge('dmarco_domains', 'Domains DMARCo has received DMARC reports for.', [[[], $this->count(Domain::class)]]);
        $this->domains($output);

        $lastReceived = $this->intakeStatus->lastReceived();
        if (null !== $lastReceived[IntakeStatus::AGGREGATE]) {
            $output->gauge(
                'dmarco_last_report_received_timestamp_seconds',
                'When the latest DMARC aggregate report was received, as a Unix time. The same as dmarco_report_last_received_timestamp_seconds{type="aggregate"}.',
                [[[], $lastReceived[IntakeStatus::AGGREGATE]->getTimestamp()]],
            );
        }
        $received = [];
        foreach ($lastReceived as $type => $at) {
            if (null !== $at) {
                $received[] = [['type' => $type], $at->getTimestamp()];
            }
        }
        $output->gauge(
            'dmarco_report_last_received_timestamp_seconds',
            'When the latest report of each type was received, as a Unix time: aggregate, tls, or failure.',
            $received,
        );

        $day = new \DateInterval('P1D');
        $period = new \DatePeriod($start, $day, $end);
        $output->gauge(
            'dmarco_reports',
            sprintf('Reports of the last %d full days, by type: aggregate and tls by the day they began, failure by the day it arrived.', self::WINDOW_DAYS),
            [
                [['type' => IntakeStatus::AGGREGATE], $this->reportRepository->getReportCountInDatePeriod($period)],
                [['type' => IntakeStatus::TLS], $this->tlsReportRepository->countBeganBetween($start, $end)],
                [['type' => IntakeStatus::FAILURE], $this->failureReportRepository->countReceivedBetween($start, $end)],
            ],
        );

        $this->dmarc($output, $period, new \DatePeriod($end->modify('-1 day'), $day, $end));
        $this->tls($output, $start, $end);
        $this->failure($output, $start, $end);
        $this->mailboxes($output);
        $this->queues($output);

        return $output->toString();
    }

    private function dmarc(MetricsWriter $output, \DatePeriod $period, \DatePeriod $yesterday): void
    {
        $messages = [];
        $blocked = [];
        $failedDelivered = [];
        foreach ($this->reportRepository->getTrafficByDomain($period) as $row) {
            $messages[] = [['domain' => $row['domain'], 'result' => 'pass'], $row['passed']];
            $messages[] = [['domain' => $row['domain'], 'result' => 'fail'], $row['messages'] - $row['passed']];
            $blocked[] = [['domain' => $row['domain']], $row['blocked']];
            $failedDelivered[] = [['domain' => $row['domain']], $row['failedDelivered']];
        }

        $yesterdayMessages = [];
        $yesterdayFailedDelivered = [];
        foreach ($this->reportRepository->getTrafficByDomain($yesterday) as $row) {
            $yesterdayMessages[] = [['domain' => $row['domain'], 'result' => 'pass'], $row['passed']];
            $yesterdayMessages[] = [['domain' => $row['domain'], 'result' => 'fail'], $row['messages'] - $row['passed']];
            $yesterdayFailedDelivered[] = [['domain' => $row['domain']], $row['failedDelivered']];
        }

        $output->gauge(
            'dmarco_dmarc_messages',
            sprintf('Messages in DMARC aggregate reports of the last %d full days, by domain and DMARC result.', self::WINDOW_DAYS),
            $messages,
        );
        $output->gauge(
            'dmarco_dmarc_messages_quarantined_or_rejected',
            sprintf('Messages receivers quarantined or rejected in the last %d full days, by domain.', self::WINDOW_DAYS),
            $blocked,
        );
        $output->gauge(
            'dmarco_dmarc_messages_failed_delivered',
            sprintf('Messages that failed DMARC and were delivered all the same in the last %d full days, by domain.', self::WINDOW_DAYS),
            $failedDelivered,
        );
        $output->gauge(
            'dmarco_dmarc_messages_yesterday',
            'Messages in DMARC aggregate reports of yesterday, UTC, by domain and DMARC result.',
            $yesterdayMessages,
        );
        $output->gauge(
            'dmarco_dmarc_messages_failed_delivered_yesterday',
            'Messages that failed DMARC and were delivered all the same yesterday, UTC, by domain.',
            $yesterdayFailedDelivered,
        );
    }

    /**
     * The DMARC policy each domain publishes in DNS, as the last check read
     * it, and whether the domain is still in DNS at all.
     */
    private function domains(MetricsWriter $output): void
    {
        $policies = [];
        $active = [];
        $seen = [];
        // The oldest of the spellings reporters used for a name stands for it,
        // as a series may appear only once.
        foreach ($this->domainRepository->findBy([], ['createdAt' => 'ASC']) as $domain) {
            $name = strtolower($domain->getDomain());
            if (isset($seen[$name]) || !str_contains($name, '.') || false === filter_var($name, \FILTER_VALIDATE_DOMAIN, \FILTER_FLAG_HOSTNAME)) {
                continue;
            }
            $seen[$name] = true;

            $active[] = [['domain' => $name], $domain->isInactive() ? 0 : 1];
            $policy = self::policy($domain->getDmarcRecord());
            if (null !== $policy) {
                $policies[] = [['domain' => $name, 'policy' => $policy['p'], 'subdomain_policy' => $policy['sp']], $policy['pct']];
            }
        }

        $output->gauge('dmarco_domain_active', 'Whether a domain is still in DNS; 0 once three checks over three days found nothing.', $active);
        $output->gauge('dmarco_domain_policy', 'The DMARC policy a domain publishes, as the last DNS check read it; the value is pct=, the share of failing mail it applies to.', $policies);
    }

    /**
     * The p=, sp= and pct= of a DMARC record, or null when it has no p=.
     *
     * @return null|array{p: string, sp: string, pct: int}
     */
    private static function policy(?string $record): ?array
    {
        $tags = [];
        foreach (explode(';', (string) $record) as $part) {
            $pair = explode('=', $part, 2);
            if (2 === \count($pair)) {
                $tags[strtolower(trim($pair[0]))] = strtolower(trim($pair[1]));
            }
        }
        if (!isset($tags['p']) || '' === $tags['p']) {
            return null;
        }

        $percent = filter_var($tags['pct'] ?? '100', \FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);

        return [
            'p' => $tags['p'],
            'pct' => false === $percent ? 100 : $percent,
            'sp' => isset($tags['sp']) && '' !== $tags['sp'] ? $tags['sp'] : $tags['p'],
        ];
    }

    private function tls(MetricsWriter $output, \DateTimeImmutable $start, \DateTimeImmutable $end): void
    {
        $sessions = [];
        foreach ($this->tlsReportRepository->getSessionsByDomain($start, $end) as $row) {
            $sessions[] = [['domain' => $row['domain'], 'result' => 'successful'], $row['successful']];
            $sessions[] = [['domain' => $row['domain'], 'result' => 'failed'], $row['failed']];
        }

        $output->gauge(
            'dmarco_tls_sessions',
            sprintf('SMTP TLS sessions in TLS reports of the last %d full days, by policy domain and result.', self::WINDOW_DAYS),
            $sessions,
        );
    }

    private function failure(MetricsWriter $output, \DateTimeImmutable $start, \DateTimeImmutable $end): void
    {
        $reports = [];
        foreach ($this->failureReportRepository->countByDomain($start, $end) as $domain => $count) {
            $reports[] = [['domain' => $domain], $count];
        }

        $output->gauge(
            'dmarco_failure_reports',
            sprintf('DMARC failure reports received in the last %d full days, by the domain they are about.', self::WINDOW_DAYS),
            $reports,
        );
    }

    private function mailboxes(MetricsWriter $output): void
    {
        $up = [];
        $failures = [];
        $lastSuccess = [];
        foreach ($this->mailboxRepository->findAllByName() as $mailbox) {
            if (!$mailbox->isEnabled()) {
                continue;
            }
            $labels = ['mailbox' => $mailbox->getName()];
            $up[] = [$labels, 0 === $mailbox->getConsecutiveFailures() ? 1 : 0];
            $failures[] = [$labels, $mailbox->getConsecutiveFailures()];
            $successAt = $mailbox->getLastSuccessAt();
            if (null !== $successAt) {
                $lastSuccess[] = [$labels, $successAt->getTimestamp()];
            }
        }

        $output->gauge('dmarco_mailbox_up', 'Whether the last read of a mailbox succeeded.', $up);
        $output->gauge('dmarco_mailbox_consecutive_failures', 'Failed reads of a mailbox since the last one that succeeded.', $failures);
        $output->gauge('dmarco_mailbox_last_success_timestamp_seconds', 'When a mailbox was last read, as a Unix time.', $lastSuccess);
    }

    private function queues(MetricsWriter $output): void
    {
        $samples = [];
        foreach (self::QUEUES as $name) {
            try {
                $transport = $this->transports->get($name);
                if (!$transport instanceof MessageCountAwareInterface) {
                    continue;
                }

                $samples[] = [['queue' => $name], $transport->getMessageCount()];
            } catch (\Throwable $e) {
                // A queue that cannot be counted is left out, not the page.
                $this->logger->warning('A queue could not be counted for the metrics.', ['exception' => $e, 'queue' => $name]);
            }
        }

        $output->gauge('dmarco_queue_messages', 'Messages waiting in a queue; failed holds those that failed for good.', $samples);
    }

    /**
     * @param class-string $class
     */
    private function count(string $class): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(x)')
            ->from($class, 'x')
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }
}
