<?php

declare(strict_types=1);

namespace App\Service\DMARC;

use App\Entity\DMARC\Domain;
use App\Entity\User\BlocklistEntry;
use App\Enum\User\BlocklistEntryKind;
use App\Repository\DMARC\ReportRepository;
use App\Repository\User\BlocklistEntryRepository;
use App\Service\User\BlocklistMatcher;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Takes a domain out of DMARCo with all of its reports, and on request puts
 * it on the blocklist, so that its next report does not bring it back.
 */
final readonly class DomainRemover
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ReportRepository $reportRepository,
        private BlocklistEntryRepository $blocklistEntryRepository,
    ) {}

    /**
     * @return int the number of reports deleted with the domain
     */
    public function remove(Domain $domain, bool $blocklist): int
    {
        $name = $domain->getDomain();

        return $this->entityManager->wrapInTransaction(function () use ($domain, $name, $blocklist): int {
            // The blocklist entry goes first, so a report processed while the
            // reports are being deleted is already turned away.
            if ($blocklist) {
                $pattern = BlocklistMatcher::normalizeValue($name);
                if (null === $this->blocklistEntryRepository->findOneBy(['pattern' => $pattern])) {
                    $this->entityManager->persist(new BlocklistEntry($pattern, BlocklistEntryKind::DOMAIN));
                    $this->entityManager->flush();
                }
            }

            $deleted = $this->reportRepository->deleteReportsForDomain($name);

            $this->entityManager->remove($domain);
            $this->entityManager->flush();

            return $deleted;
        });
    }
}
