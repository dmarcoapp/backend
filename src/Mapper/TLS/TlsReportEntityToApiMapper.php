<?php

declare(strict_types=1);

namespace App\Mapper\TLS;

use App\DTO\Output\TLS\TlsReportApi;
use App\DTO\Output\TLS\TlsReportPolicyApi;
use App\Entity\TLS\TlsReport;
use App\Entity\TLS\TlsReportPolicy;
use Symfonycasts\MicroMapper\AsMapper;
use Symfonycasts\MicroMapper\MapperInterface;

#[AsMapper(from: TlsReport::class, to: TlsReportApi::class)]
final readonly class TlsReportEntityToApiMapper implements MapperInterface
{
    /** Set in the context to include the policies, as the single report does. */
    public const string WITH_POLICIES = 'with_policies';

    #[\Override]
    public function load(object $from, string $toClass, array $context): TlsReportApi
    {
        assert($from instanceof TlsReport);
        $id = $from->getId();
        if (null === $id) {
            throw new \LogicException('TLS report ID is missing.');
        }

        return new TlsReportApi($id);
    }

    #[\Override]
    public function populate(object $from, object $to, array $context): object
    {
        assert($from instanceof TlsReport);
        assert($to instanceof TlsReportApi);

        $to->organizationName = $from->getOrganizationName();
        $to->reportId = $from->getReportId();
        $to->contactInfo = $from->getContactInfo();
        $to->beginDate = $from->getBeginDate();
        $to->endDate = $from->getEndDate();
        $to->successfulSessions = $from->getSuccessfulSessions();
        $to->failedSessions = $from->getFailedSessions();
        $to->receivedAt = $from->getReceivedAt();
        $to->source = $from->getSource();
        $to->fromAddress = $from->getFromAddress();
        $to->policyDomains = array_values(array_unique(array_map(
            static fn (TlsReportPolicy $policy): string => $policy->getPolicyDomain(),
            $from->getPolicies()->toArray(),
        )));

        if (true === ($context[self::WITH_POLICIES] ?? false)) {
            $to->policies = array_values(array_map(
                static fn (TlsReportPolicy $policy): TlsReportPolicyApi => new TlsReportPolicyApi(
                    policyType: $policy->getPolicyType(),
                    policyDomain: $policy->getPolicyDomain(),
                    policyStrings: $policy->getPolicyStrings(),
                    mxHosts: $policy->getMxHosts(),
                    successfulSessions: $policy->getSuccessfulSessions(),
                    failedSessions: $policy->getFailedSessions(),
                    failureDetails: $policy->getFailureDetails(),
                ),
                $from->getPolicies()->toArray(),
            ));
        }

        return $to;
    }
}
