<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\DTO\Output\User\WeeklyOverview\DomainSummary;
use App\DTO\Output\User\WeeklyOverview\WeeklyOverview;
use App\Entity\DMARC\Domain;
use App\Entity\Intake\Mailbox;
use App\Entity\Notification\Notification;
use App\Enum\Notification\NotificationEvent;
use App\Enum\Notification\NotificationSeverity;
use App\Enum\User\WeeklyFindingType;
use App\Service\User\DMARC\WeeklyOverviewMailer;
use Twig\Environment;

/**
 * Words every kind of notification. What goes into the title, the body and
 * the facts may end up on a phone's lock screen or in a shared chat, so it
 * names domains and mailboxes but never an error text from a server, a
 * password or the contents of a report.
 */
final readonly class NotificationFactory
{
    // How many domains needing attention the weekly overview names in a
    // channel message before it only counts the rest.
    private const int DOMAINS_NAMED = 3;

    public function __construct(
        private Environment $twig,
    ) {}

    public function weeklyOverview(WeeklyOverview $overview, string $recipient): Notification
    {
        $attention = $overview->domainsNeedingAttention();
        $traffic = $overview->traffic;
        $passRate = $traffic->passRate();

        $failingMailboxes = $overview->failingMailboxes;
        $body = match (true) {
            !$overview->hasReports() && [] !== $failingMailboxes => sprintf(
                'No DMARC reports arrived last week, and DMARCo cannot read %s, which is the likely reason. The Platform page says why.',
                self::mailboxNames($failingMailboxes),
            ),
            !$overview->hasReports() => 'No DMARC reports arrived last week. If you expected some, check that the DMARC records send them to DMARCo.',
            [] === $attention => sprintf('%s of %s passed DMARC. No domain needs attention.', self::percent($passRate), self::messages($traffic->messages)),
            default => sprintf(
                '%s of %s passed DMARC. Needs attention: %s.',
                self::percent($passRate),
                self::messages($traffic->messages),
                self::domainNames($attention),
            ),
        };
        $finding = self::topFinding($overview);
        if (null !== $finding) {
            $body .= ' '.$finding;
        }
        if ($overview->hasReports() && [] !== $failingMailboxes) {
            $body .= sprintf(' DMARCo cannot read %s, so some reports may be missing.', self::mailboxNames($failingMailboxes));
        }
        if (null !== $overview->availableUpdate) {
            $body .= sprintf(' DMARCo %s is out.', $overview->availableUpdate);
        }

        $facts = [];
        if ($overview->hasReports()) {
            $facts = [
                ['label' => 'Messages', 'value' => number_format($traffic->messages)],
                ['label' => 'Passed DMARC', 'value' => self::percent($passRate)],
                ['label' => 'Failed, still delivered', 'value' => number_format($traffic->failedDelivered)],
                ['label' => 'Rejected or quarantined', 'value' => number_format($traffic->blocked)],
                ['label' => 'Aggregate reports', 'value' => number_format($overview->reportCount)],
            ];
        }
        if ($overview->hasTlsReports()) {
            $sessions = $overview->tlsSuccessfulSessions() + $overview->tlsFailedSessions();
            $facts[] = ['label' => 'TLS reports', 'value' => number_format($overview->tlsReportCount)];
            $facts[] = ['label' => 'TLS sessions failed', 'value' => sprintf('%s of %s', number_format($overview->tlsFailedSessions()), number_format($sessions))];
        }
        if ($overview->failureReportCount() > 0) {
            $facts[] = ['label' => 'Failure reports', 'value' => number_format($overview->failureReportCount())];
        }

        return new Notification(
            NotificationEvent::WEEKLY_OVERVIEW,
            [] === $attention && [] === $failingMailboxes ? NotificationSeverity::INFO : NotificationSeverity::WARNING,
            WeeklyOverviewMailer::subject($overview),
            $body,
            $facts,
            self::weeklyLink($overview),
            $this->weeklyDetails($overview, $recipient),
        );
    }

    public function mailboxFailing(Mailbox $mailbox): Notification
    {
        return new Notification(
            NotificationEvent::MAILBOX_FAILING,
            NotificationSeverity::WARNING,
            sprintf('Mailbox "%s" cannot be read', $mailbox->getName()),
            sprintf(
                'DMARCo failed to read it %d times in a row. Reports wait in the mailbox until it can be read again. The mailbox log on the Platform page says why.',
                $mailbox->getConsecutiveFailures(),
            ),
            [
                ['label' => 'Mailbox', 'value' => $mailbox->getName()],
                ['label' => 'Server', 'value' => $mailbox->getHost()],
            ],
            '/platform?tab=intake',
        );
    }

    public function mailboxRecovered(Mailbox $mailbox): Notification
    {
        return new Notification(
            NotificationEvent::MAILBOX_RECOVERED,
            NotificationSeverity::INFO,
            sprintf('Mailbox "%s" can be read again', $mailbox->getName()),
            'DMARCo read the mailbox again after it had failed, and takes in the reports waiting there.',
            [
                ['label' => 'Mailbox', 'value' => $mailbox->getName()],
                ['label' => 'Server', 'value' => $mailbox->getHost()],
            ],
            '/platform?tab=intake',
        );
    }

    public function domainInactive(Domain $domain): Notification
    {
        return new Notification(
            NotificationEvent::DOMAIN_INACTIVE,
            NotificationSeverity::WARNING,
            sprintf('%s is gone from DNS', $domain->getDomain()),
            'Three checks over three days found no DNS records for the domain, so it may have expired. Its reports stay until you delete the domain. It turns active again if DNS answers for it.',
            [['label' => 'Domain', 'value' => $domain->getDomain()]],
            '/domains/'.($domain->getId()?->toRfc4122() ?? rawurlencode($domain->getDomain())),
        );
    }

    public function loginUnusual(?string $ip, ?string $userAgent): Notification
    {
        return new Notification(
            NotificationEvent::LOGIN_UNUSUAL,
            NotificationSeverity::CRITICAL,
            'Sign-in from a new address',
            'Your account was signed in to from an IP address it has not used before. If it was you, there is nothing to do. If it was not, change your password right away on your profile page, which signs out every other session. If you cannot sign in, set a new password on your server: docker compose exec php bin/console app:user:reset-password',
            [
                ['label' => 'IP address', 'value' => $ip ?? 'Unknown'],
                ['label' => 'Device', 'value' => mb_substr($userAgent ?? 'Unknown', 0, 300)],
            ],
            '/profile',
        );
    }

    public function passwordChanged(): Notification
    {
        return new Notification(
            NotificationEvent::PASSWORD_CHANGED,
            NotificationSeverity::WARNING,
            'Your password was changed',
            'The account password was changed, and every other session was signed out. If you did not change it, set a new password on your server right away: docker compose exec php bin/console app:user:reset-password',
            [],
            '/profile',
        );
    }

    public function twoFactorEnabled(): Notification
    {
        return new Notification(
            NotificationEvent::TWO_FACTOR_ENABLED,
            NotificationSeverity::INFO,
            'Authenticator app turned on',
            'Signing in now asks for a code from your authenticator app as well as the password.',
            [],
            '/profile',
        );
    }

    public function twoFactorDisabled(): Notification
    {
        return new Notification(
            NotificationEvent::TWO_FACTOR_DISABLED,
            NotificationSeverity::WARNING,
            'Authenticator app turned off',
            'Signing in no longer asks for a code from an authenticator app. If you did not turn it off, change your password right away on your profile page, which signs out every other session, and turn the app on again. If you cannot sign in, set a new password on your server: docker compose exec php bin/console app:user:reset-password',
            [],
            '/profile',
        );
    }

    /**
     * The plain-text weekly email without its footer, so the dashboard can
     * show the whole overview later.
     */
    private function weeklyDetails(WeeklyOverview $overview, string $recipient): ?string
    {
        try {
            $text = $this->twig->render('emails/user/dmarc/weekly-overview.txt.twig', [
                'overview' => $overview,
                'recipient' => $recipient,
            ]);
        } catch (\Throwable) {
            return null;
        }

        $footer = strrpos($text, "\n--\n");

        return trim(false === $footer ? $text : substr($text, 0, $footer));
    }

    /**
     * Where the weekly overview leads: the one domain that needs attention,
     * the Platform page when reports stopped because a mailbox fails, or
     * else the dashboard.
     */
    private static function weeklyLink(WeeklyOverview $overview): string
    {
        $attention = $overview->domainsNeedingAttention();
        if (1 === \count($attention) && null !== $attention[0]->domainId) {
            return '/domains/'.$attention[0]->domainId;
        }
        if (!$overview->hasReports() && $overview->hasFailingMailboxes()) {
            return '/platform?tab=intake';
        }

        return '/dashboard';
    }

    /**
     * The first thing to look at, in one sentence, for the channels that
     * show only a short message.
     */
    private static function topFinding(WeeklyOverview $overview): ?string
    {
        $finding = $overview->findings[0] ?? null;
        if (null === $finding) {
            return null;
        }

        $domain = $finding->domain->domain;

        return match ($finding->type) {
            WeeklyFindingType::UNALIGNED_SERVICE => sprintf(
                'First to look at: %s DKIM-signed by %s, not by %s. If you use that service, set up DKIM for %s in it.',
                self::messages($finding->messages),
                (string) $finding->signingDomain,
                $domain,
                $domain,
            ),
            WeeklyFindingType::DELIVERED_FAILURES => sprintf(
                'First to look at: %s that failed DMARC %s still delivered as %s%s.',
                self::messages($finding->delivered),
                1 === $finding->delivered ? 'was' : 'were',
                $domain,
                null === $finding->topSource ? '' : ', most from '.$finding->topSource->ip,
            ),
            WeeklyFindingType::NEW_DOMAIN => sprintf('%s started reporting.', $domain),
            WeeklyFindingType::QUIET_DOMAIN => sprintf('%s sent no reports, after %s the week before.', $domain, self::messages($finding->messages)),
        };
    }

    /**
     * The domains by name, the first few of them, so a channel message stays
     * short however many domains need attention: "a.example, b.example,
     * c.example, and 17 more".
     *
     * @param list<DomainSummary> $domains
     */
    private static function domainNames(array $domains): string
    {
        $names = array_map(static fn (DomainSummary $domain): string => $domain->domain, \array_slice($domains, 0, self::DOMAINS_NAMED));
        $more = \count($domains) - \count($names);

        return implode(', ', $names).($more > 0 ? sprintf(', and %d more', $more) : '');
    }

    /**
     * @param list<string> $names
     */
    private static function mailboxNames(array $names): string
    {
        $quoted = array_map(static fn (string $name): string => '"'.$name.'"', $names);
        if (1 === \count($quoted)) {
            return 'the mailbox '.$quoted[0];
        }
        $last = array_pop($quoted);

        return 'the mailboxes '.implode(', ', $quoted).' and '.$last;
    }

    private static function percent(?float $rate): string
    {
        return null === $rate ? '-' : number_format($rate * 100, 1).'%';
    }

    private static function messages(int $count): string
    {
        return number_format($count).(1 === $count ? ' message' : ' messages');
    }
}
