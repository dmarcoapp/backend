<?php

declare(strict_types=1);

namespace App\Service\Intake;

use App\Entity\Email\Email;
use App\Enum\Notification\NotificationEvent;
use App\Repository\DMARC\FailureReportRepository;
use App\Repository\Intake\MailboxRepository;
use App\Repository\TLS\TlsReportRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Whether reports are coming in: when each kind last arrived, and how the
 * mailboxes DMARCo reads are doing. The dashboard, the metrics and the
 * weekly overview all ask this, so they tell the same story.
 */
final readonly class IntakeStatus
{
    public const string AGGREGATE = 'aggregate';
    public const string TLS = 'tls';
    public const string FAILURE = 'failure';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TlsReportRepository $tlsReportRepository,
        private FailureReportRepository $failureReportRepository,
        private MailboxRepository $mailboxRepository,
    ) {}

    /**
     * When the latest report of each kind was received, null for a kind
     * none has arrived of.
     *
     * @return array{aggregate: ?\DateTimeImmutable, tls: ?\DateTimeImmutable, failure: ?\DateTimeImmutable}
     */
    public function lastReceived(): array
    {
        $aggregate = $this->entityManager->createQueryBuilder()
            ->select('MAX(e.createdAt)')
            ->from(Email::class, 'e')
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return [
            self::AGGREGATE => self::toDate($aggregate),
            self::TLS => $this->tlsReportRepository->lastReceivedAt(),
            self::FAILURE => $this->failureReportRepository->lastReceivedAt(),
        ];
    }

    /**
     * The mailboxes that are switched on, by name. A mailbox counts as failing
     * after as many failed reads in a row as the failing notification waits for.
     *
     * @return list<array{name: string, failing: bool, consecutiveFailures: int, lastSuccessAt: ?\DateTimeImmutable}>
     */
    public function mailboxes(): array
    {
        $mailboxes = [];
        foreach ($this->mailboxRepository->findAllByName() as $mailbox) {
            if (!$mailbox->isEnabled()) {
                continue;
            }

            $mailboxes[] = [
                'name' => $mailbox->getName(),
                'failing' => $mailbox->getConsecutiveFailures() >= NotificationEvent::MAILBOX_FAILING_AFTER,
                'consecutiveFailures' => $mailbox->getConsecutiveFailures(),
                'lastSuccessAt' => $mailbox->getLastSuccessAt(),
            ];
        }

        return $mailboxes;
    }

    /**
     * The names of the mailboxes that are failing.
     *
     * @return list<string>
     */
    public function failingMailboxes(): array
    {
        return array_values(array_map(
            static fn (array $mailbox): string => $mailbox['name'],
            array_filter($this->mailboxes(), static fn (array $mailbox): bool => $mailbox['failing']),
        ));
    }

    private static function toDate(mixed $value): ?\DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }

        return new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }
}
