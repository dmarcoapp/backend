<?php

declare(strict_types=1);

namespace App\MessageHandler\DMARC;

use App\Helper\DMARC;
use App\Message\DMARC\ProcessDomain;
use App\Repository\DMARC\DomainRepository;
use App\Service\Intake\IntakeAddress;
use App\Service\Intake\IntakeAddresses;
use App\Service\Notification\NotificationFactory;
use App\Service\Notification\Notifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ProcessDomainHandler
{
    // A domain that still has a zone answers at least one of these at its own
    // name. An expired or deleted domain answers none of them.
    private const array PRESENCE_RECORD_TYPES = [DNS_SOA, DNS_NS, DNS_A, DNS_AAAA, DNS_MX, DNS_TXT];

    public function __construct(
        private DomainRepository $domainRepository,
        private EntityManagerInterface $entityManager,
        private IntakeAddresses $intakeAddresses,
        private NotificationFactory $notificationFactory,
        private Notifier $notifier,
    ) {}

    public function __invoke(ProcessDomain $message): void
    {
        $domain = $this->domainRepository->find($message->domainId);
        if (!$domain) {
            return;
        }

        $checkedAt = new \DateTimeImmutable();
        $domain->setLastChecked($checkedAt);

        $wasInactive = $domain->isInactive();
        $presence = $this->isInDns($domain->getDomain());
        if (true === $presence) {
            $domain->recordFoundInDns();
        } elseif (false === $presence) {
            $domain->recordMissingFromDns($checkedAt);
        }

        // Said once, when the domain turns inactive, not on every check after.
        if (!$wasInactive && $domain->isInactive()) {
            $this->notifier->notify($this->notificationFactory->domainInactive($domain));
        }

        $intakeAddresses = array_map(static fn (IntakeAddress $address): string => $address->address, $this->intakeAddresses->all());

        $dmarcHost = sprintf('_dmarc.%s', $domain->getDomain());

        try {
            $records = dns_get_record($dmarcHost, DNS_TXT);

            if (empty($records)) {
                return;
            }

            // TODO: save TTL and do not check until TTL expires
            foreach ($records as $record) {
                if (isset($record['txt']) && str_starts_with($record['txt'], 'v=DMARC1')) {
                    $domain->setDmarcRecord($record['txt']);
                    $domain->setProtectionLevel(DMARC::dmarcProtectionLevel($record['txt']));
                    $domain->setIsConfiguredCorrectly(array_any(
                        $intakeAddresses,
                        static fn (string $address): bool => DMARC::checkConfiguration($record['txt'], $address),
                    ));

                    break;
                }
            }
        } finally {
            $this->entityManager->flush();
        }
    }

    /**
     * True when DNS has any record at the domain's own name, false when it has
     * none, and null when a lookup failed, so a resolver outage never counts
     * as the domain being gone.
     */
    private function isInDns(string $name): ?bool
    {
        foreach (self::PRESENCE_RECORD_TYPES as $type) {
            // dns_get_record() answers an empty array for a name or type that
            // does not exist, and false with a warning when the lookup failed.
            $records = @dns_get_record($name, $type);
            if (false === $records) {
                return null;
            }
            if ([] !== $records) {
                return true;
            }
        }

        return false;
    }
}
