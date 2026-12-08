<?php

declare(strict_types=1);

namespace App\Service\User\DMARC;

use App\DTO\Output\User\WeeklyOverview\WeeklyOverview;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\Address;

/**
 * The weekly overview as an email. It goes out through the email channels
 * that take the weekly overview, see App\Service\Notification\Sender\EmailSender.
 */
final readonly class WeeklyOverviewMailer
{
    public static function build(string $recipient, WeeklyOverview $overview): TemplatedEmail
    {
        return new TemplatedEmail()
            ->to(new Address($recipient))
            ->subject(self::subject($overview))
            ->htmlTemplate('emails/user/dmarc/weekly-overview.html.twig')
            ->textTemplate('emails/user/dmarc/weekly-overview.txt.twig')
            ->context([
                'overview' => $overview,
                'recipient' => $recipient,
            ])
        ;
    }

    /**
     * Says what the week came down to, so the inbox list alone tells whether
     * the email needs opening.
     */
    public static function subject(WeeklyOverview $overview): string
    {
        $attention = $overview->domainsNeedingAttention();

        $outcome = match (true) {
            !$overview->hasReports() && $overview->hasFailingMailboxes() => 'no reports received, a mailbox cannot be read',
            !$overview->hasReports() => 'no reports received',
            1 === \count($attention) => $attention[0]->domain.' needs attention',
            \count($attention) > 1 => \count($attention).' domains need attention',
            $overview->hasFailingMailboxes() => 'a mailbox cannot be read',
            default => 'no issues found',
        };

        return \sprintf('DMARC weekly, %s: %s', $overview->periodLabel(), $outcome);
    }
}
