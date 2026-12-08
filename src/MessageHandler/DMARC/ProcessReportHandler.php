<?php

declare(strict_types=1);

namespace App\MessageHandler\DMARC;

use App\DTO\Input\DMARC\ReportXML\Dkim;
use App\DTO\Input\DMARC\ReportXML\Feedback;
use App\DTO\Input\DMARC\ReportXML\PolicyOverrideReason;
use App\DTO\Input\DMARC\ReportXML\Spf;
use App\Entity\DMARC\IpInfo;
use App\Entity\DMARC\ReportRecord;
use App\Enum\DMARC\AlignmentType;
use App\Enum\DMARC\DispositionType;
use App\Enum\DMARC\DKIMAlign;
use App\Enum\DMARC\SPFAlign;
use App\Enum\DMARC\SPFResult;
use App\Message\DMARC\ProcessReport;
use App\Repository\DMARC\ReportRepository;
use App\Service\DMARC\ReportXMLException;
use App\Service\DMARC\ReportXMLProcessor;
use App\Service\IpLookup\DnsTimeBudget;
use App\Service\IpLookup\IpLookupInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final readonly class ProcessReportHandler
{
    /** How long reverse DNS may take for the new sources of one report. */
    private const float DNS_SECONDS_PER_REPORT = 60.0;

    /** RFC 9990 allows one <error>; older reports may list more. */
    private const int MAX_REPORT_ERRORS = 20;

    public function __construct(
        private ReportRepository $reportRepository,
        private EntityManagerInterface $entityManager,
        private ReportXMLProcessor $reportXMLProcessor,
        private IpLookupInterface $ipLookup,
        private LoggerInterface $logger,
        private DnsTimeBudget $dnsTimeBudget = new DnsTimeBudget(),
    ) {}

    public function __invoke(ProcessReport $message): void
    {
        $this->dnsTimeBudget->start(self::DNS_SECONDS_PER_REPORT);

        try {
            $this->process($message);
        } finally {
            $this->dnsTimeBudget->reset();
        }
    }

    private function process(ProcessReport $message): void
    {
        $report = $this->reportRepository->find($message->reportId);

        if (!$report) {
            return;
        }

        if ($report->isProcessed()) {
            return;
        }

        $rawXml = $report->getRawXML();

        if (empty($rawXml)) {
            throw new \LogicException('Report XML should not be empty at this point.');
        }

        try {
            $feedbackDTO = $this->reportXMLProcessor->deserialize($rawXml);
        } catch (ReportXMLException $e) {
            throw new UnrecoverableMessageHandlingException('Failed to deserialize report XML.', previous: $e);
        }

        $reportMetadataDTO = $feedbackDTO->getReportMetadata();
        $policyPublishedDTO = $feedbackDTO->getPolicyPublished();

        // A copy stored by an earlier version, before copies were recognized
        // on arrival, waits here alongside the report it repeats.
        $copyOf = $this->reportRepository->findOneBy([
            'beginDate' => \DateTimeImmutable::createFromFormat('U', (string) $reportMetadataDTO->getDateRange()->getBegin()),
            'domain' => $policyPublishedDTO->getDomain(),
            'reportId' => $reportMetadataDTO->getReportId(),
            'reportingOrganization' => $reportMetadataDTO->getOrgName(),
        ]);
        if (null !== $copyOf && $copyOf !== $report) {
            $this->logger->info('Report already received, dropping the copy.', [
                'reportId' => $copyOf->getId()?->toRfc4122(),
            ]);
            $this->entityManager->remove($report->getEmail() ?? $report);
            $this->entityManager->flush();

            return;
        }

        $adkimPolicy = $policyPublishedDTO->getAdkim();
        $aspfPolicy = $policyPublishedDTO->getAspf();
        $pPolicy = $policyPublishedDTO->getP() ?? DispositionType::UNKNOWN->value;

        $report
            ->setReportingOrganization($reportMetadataDTO->getOrgName())
            ->setReportingOrganizationEmail($reportMetadataDTO->getEmail())
            ->setReportingOrganizationExtraContact($reportMetadataDTO->getExtraContactInfo())
            ->setReportId($reportMetadataDTO->getReportId())
            ->setBeginDate(
                \DateTimeImmutable::createFromFormat('U', (string) $reportMetadataDTO->getDateRange()->getBegin())
            )
            ->setEndDate(
                \DateTimeImmutable::createFromFormat('U', (string) $reportMetadataDTO->getDateRange()->getEnd())
            )
            ->setDomain($policyPublishedDTO->getDomain())
            ->setAdkimPolicy(null === $adkimPolicy ? null : AlignmentType::tryFrom($adkimPolicy))
            ->setAspfPolicy(null === $aspfPolicy ? null : AlignmentType::tryFrom($aspfPolicy))
            ->setPPolicy(DispositionType::tryFrom($pPolicy) ?? DispositionType::UNKNOWN)
            ->setSpPolicy(!empty($policyPublishedDTO->getSp()) ? DispositionType::tryFrom($policyPublishedDTO->getSp()) : null)
            ->setPctPolicy($policyPublishedDTO->getPct())
            ->setRecovered($feedbackDTO->isRecovered())
            ->setNpPolicy(!empty($policyPublishedDTO->getNp()) ? DispositionType::tryFrom($policyPublishedDTO->getNp()) : null)
            ->setTestingPolicy(self::column($policyPublishedDTO->getTesting(), 16))
            ->setDiscoveryMethod(self::column($policyPublishedDTO->getDiscoveryMethod(), 16))
            ->setFoPolicy(self::column($policyPublishedDTO->getFo(), 32))
            ->setGenerator(self::column($reportMetadataDTO->getGenerator()))
            ->setReportErrors(array_map(
                static fn (string $error): string => mb_substr($error, 0, 1000),
                array_slice($reportMetadataDTO->getErrors(), 0, self::MAX_REPORT_ERRORS),
            ) ?: null)
        ;

        $sumCount = 0;

        $dmarcPassCount = 0;
        $spfPassCount = 0;
        $dkimPassCount = 0;
        foreach ($feedbackDTO->getRecord() as $feedbackRecordDTO) {
            $rowDTO = $feedbackRecordDTO->getRow();
            $policyEvaluatedDTO = $rowDTO->getPolicyEvaluated();
            $dkimAuthResultDTO = $feedbackRecordDTO->getAuthResults()->getDkim() ?? [];
            $spfAuthResultDTO = $feedbackRecordDTO->getAuthResults()->getSpf();

            $sumCount += $rowDTO->getCount();

            $reportRecord = new ReportRecord()
                ->setSourceIp($rowDTO->getSourceIp())
                ->setCount($rowDTO->getCount())
                ->setDisposition($this->disposition($policyEvaluatedDTO->getDisposition()))
                ->setDkimAlign(DKIMAlign::tryFrom($policyEvaluatedDTO->getDkim()) ?? DKIMAlign::UNKNOWN)
                ->setSpfAlign(SPFAlign::tryFrom($policyEvaluatedDTO->getSpf()) ?? SPFAlign::UNKNOWN)
                // A message can carry many DKIM signatures and SPF results;
                // joined, they are cut to fit their 255-character columns.
                ->setDkimAuth(self::column(
                    implode('/', array_map(fn (Dkim $dkim) => $dkim->getResult(), $dkimAuthResultDTO))
                ))
                ->setDkimDomain(self::column(
                    implode('/', array_map(fn (Dkim $dkim) => $dkim->getDomain(), $dkimAuthResultDTO))
                ))
                ->setDkimSelector(self::column(
                    implode('/', array_map(fn (Dkim $dkim) => $dkim->getSelector(), $dkimAuthResultDTO))
                ))
                ->setSpfAuth(
                    SPFResult::tryFrom(self::envelopeSpf($spfAuthResultDTO)?->getResult() ?? 'unknown') ?? SPFResult::UNKNOWN
                )
                ->setSpfDomain(self::column(
                    implode('/', array_map(fn (Spf $spf) => $spf->getDomain(), $spfAuthResultDTO))
                ))
                ->setHeaderFrom(self::column($feedbackRecordDTO->getIdentifiers()->getHeaderFrom()))
                ->setEnvelopeFrom(self::column(
                    $feedbackRecordDTO->getIdentifiers()->getEnvelopeFrom() ?? self::envelopeSenderDomain($spfAuthResultDTO)
                ))
                ->setEnvelopeTo(self::column($feedbackRecordDTO->getIdentifiers()->getEnvelopeTo()))
                ->setHumanResults(self::humanResults($dkimAuthResultDTO, $spfAuthResultDTO))
                ->setOverrideReasons(array_map(
                    static fn (PolicyOverrideReason $reason): array => ['type' => $reason->getType(), 'comment' => $reason->getComment()],
                    $policyEvaluatedDTO->getReasons(),
                ) ?: null)
            ;

            try {
                $lookupResult = $this->ipLookup->lookup($rowDTO->getSourceIp());
                if (!empty($lookupResult)) {
                    $ipInfo = new IpInfo()
                        ->setOrgName($lookupResult['name'] ?? null)
                        ->setOrgCountry($lookupResult['country'] ?? null)
                        ->setOrgAbuseEmail($lookupResult['email']['abuse'] ?? null)
                        ->setOrgTechEmail($lookupResult['email']['tech'] ?? null)
                        ->setHostname(self::column($lookupResult['hostname'] ?? null))
                        ->setHostnameVerified($lookupResult['hostnameVerified'] ?? false)
                        ->setService($lookupResult['service'] ?? null)
                    ;
                    $reportRecord->setSourceIpInfo($ipInfo);
                }
            } catch (\InvalidArgumentException $e) {
                $this->logger->error('Failed to lookup IP address.', [
                    'ip' => $rowDTO->getSourceIp(),
                    'error' => $e->getMessage(),
                ]);
            }

            $this->entityManager->persist($reportRecord);
            $report->addRecord($reportRecord);

            // Compliance is the share of messages, not of rows, and DMARC
            // passes on an aligned DKIM or SPF result. The disposition says
            // nothing about it: under p=none a failing message is "none" too.
            $dkimAligned = DKIMAlign::PASS === $reportRecord->getDkimAlign();
            $spfAligned = SPFAlign::PASS === $reportRecord->getSpfAlign();
            if ($dkimAligned || $spfAligned) {
                $dmarcPassCount += $rowDTO->getCount();
            }
            if ($dkimAligned) {
                $dkimPassCount += $rowDTO->getCount();
            }
            if ($spfAligned) {
                $spfPassCount += $rowDTO->getCount();
            }
        }

        $share = static fn (int $passCount): ?float => $sumCount > 0 ? $passCount / $sumCount : null;

        $report
            ->setSumCount($sumCount)
            ->setIsProcessed(true)
            ->setDmarcCompliance($share($dmarcPassCount))
            ->setSpfCompliance($share($spfPassCount))
            ->setDkimCompliance($share($dkimPassCount))
            ->setIsVerified($this->checkLegitimacy($feedbackDTO, $report->getEmail()?->getFromAddress() ?? ''))
        ;

        $this->entityManager->flush();
    }

    /**
     * What a reporter wrote, cut to fit a 255-character column.
     */
    private static function column(?string $value, int $length = 255): ?string
    {
        return null === $value ? null : mb_substr($value, 0, $length);
    }

    /**
     * The envelope sender's domain, from the SPF result for it, for a
     * record whose reporter left <envelope_from> out. A HELO result names a
     * server, not the sender, so it does not stand in.
     *
     * @param array<Spf> $results
     */
    private static function envelopeSenderDomain(array $results): ?string
    {
        $result = self::envelopeSpf($results);
        if (null === $result || 'helo' === $result->getScope()) {
            return null;
        }

        return strtolower($result->getDomain());
    }

    /**
     * The reporter's own words on each DKIM and SPF result, or null when it
     * gave none.
     *
     * @param array<Dkim> $dkim
     * @param array<Spf>  $spf
     *
     * @return null|list<array{method: string, domain: string, text: string}>
     */
    private static function humanResults(array $dkim, array $spf): ?array
    {
        $results = [];
        foreach ([...array_map(static fn (Dkim $result): array => ['dkim', $result->getDomain(), $result->getHumanResult()], $dkim),
            ...array_map(static fn (Spf $result): array => ['spf', $result->getDomain(), $result->getHumanResult()], $spf)] as [$method, $domain, $text]) {
            if (null !== $text) {
                $results[] = ['method' => $method, 'domain' => mb_substr($domain, 0, 255), 'text' => mb_substr($text, 0, 1000)];
            }
        }

        return [] === $results ? null : $results;
    }

    /**
     * The SPF result DMARC goes by: the one for the envelope sender
     * ("mfrom"). An RFC 9990 report can also give the HELO identity's result,
     * in either order. A result without a scope, as in RFC 7489 reports,
     * counts as the envelope sender's; a HELO result alone is taken as it is.
     *
     * @param array<Spf> $results
     */
    private static function envelopeSpf(array $results): ?Spf
    {
        foreach ($results as $result) {
            if (null === $result->getScope() || 'mfrom' === $result->getScope()) {
                return $result;
            }
        }

        return $results[0] ?? null;
    }

    /**
     * RFC 9990 reports "pass" for messages that passed DMARC under an
     * enforcing policy. Nothing was done to them, the same as "none".
     */
    private function disposition(string $disposition): DispositionType
    {
        if ('pass' === $disposition) {
            return DispositionType::NONE;
        }

        return DispositionType::tryFrom($disposition) ?? DispositionType::UNKNOWN;
    }

    private function checkLegitimacy(Feedback $feedback, string $emailFromAddress): bool
    {
        $expectedOrgNamesForSender = match ($emailFromAddress) {
            'noreply-dmarc-support@google.com' => ['google.com'],
            'dmarcreport@microsoft.com' => ['Enterprise Outlook', 'Outlook.com'],
            'no-reply@us-1.mimecastreport.com' => ['Mimecast'],
            default => null,
        };

        $isReportMetadataMatchesActualSender = $feedback->getReportMetadata()->getEmail() === $emailFromAddress;

        $isReportMetadataMatchesExpectedOrgName = !$expectedOrgNamesForSender
            || in_array($feedback->getReportMetadata()->getOrgName(), $expectedOrgNamesForSender, true);

        return $isReportMetadataMatchesActualSender && $isReportMetadataMatchesExpectedOrgName;
    }
}
