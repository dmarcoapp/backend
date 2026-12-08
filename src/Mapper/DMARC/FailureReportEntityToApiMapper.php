<?php

declare(strict_types=1);

namespace App\Mapper\DMARC;

use App\DTO\Output\DMARC\FailureReportApi;
use App\Entity\DMARC\FailureReport;
use App\Repository\DMARC\DomainRepository;
use Symfonycasts\MicroMapper\AsMapper;
use Symfonycasts\MicroMapper\MapperInterface;

#[AsMapper(from: FailureReport::class, to: FailureReportApi::class)]
final readonly class FailureReportEntityToApiMapper implements MapperInterface
{
    /** Set in the context to include every field and the original headers. */
    public const string WITH_DETAILS = 'with_details';

    public function __construct(
        private DomainRepository $domainRepository,
    ) {}

    #[\Override]
    public function load(object $from, string $toClass, array $context): FailureReportApi
    {
        assert($from instanceof FailureReport);
        $id = $from->getId();
        if (null === $id) {
            throw new \LogicException('Failure report ID is missing.');
        }

        return new FailureReportApi($id);
    }

    #[\Override]
    public function populate(object $from, object $to, array $context): object
    {
        assert($from instanceof FailureReport);
        assert($to instanceof FailureReportApi);

        $domain = $from->getReportedDomain();

        $to->receivedAt = $from->getReceivedAt();
        $to->source = $from->getSource();
        $to->fromAddress = $from->getFromAddress();
        $to->reportedDomain = $domain;
        $to->domainId = null === $domain ? null : $this->domainRepository->findOneByName($domain)?->getId()?->toRfc4122();
        $to->sourceIp = $from->getSourceIp();
        $to->authFailure = $from->getAuthFailure();
        $to->deliveryResult = $from->getDeliveryResult();
        $to->arrivalDate = $from->getArrivalDate();
        $to->originalMailFrom = $from->getOriginalMailFrom();
        $to->originalRcptTo = $from->getOriginalRcptTo();
        $to->originalFrom = $from->getOriginalFrom();
        $to->originalSubject = $from->getOriginalSubject();
        $to->userAgent = $from->getUserAgent();

        if (true === ($context[self::WITH_DETAILS] ?? false)) {
            $to->fields = $from->getFields();
            $to->originalHeaders = $from->getOriginalHeaders();
        }

        return $to;
    }
}
