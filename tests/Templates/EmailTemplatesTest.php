<?php

declare(strict_types=1);

namespace App\Tests\Templates;

use App\Entity\Notification\Notification;
use App\Enum\Notification\NotificationEvent;
use App\Enum\Notification\NotificationSeverity;
use App\DTO\Output\User\WeeklyOverview\WeeklyOverview;
use App\Tests\Api\ApiTestCase;
use App\Tests\Service\User\DMARC\WeeklyOverviewFixture;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\BodyRenderer;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\Part\DataPart;
use Twig\Environment;

/**
 * Renders every email the way the mailer does, with strict variables, and
 * checks what all of them share: the inline logo, a plain-text part and the
 * footer naming the instance.
 *
 * @internal
 */
#[CoversNothing]
final class EmailTemplatesTest extends ApiTestCase
{
    /**
     * @return iterable<string, array{string, array<string, mixed>, list<string>}>
     */
    public static function emails(): iterable
    {

        yield 'password changed' => ['user/password-change', ['name' => 'Alex'], ['was just changed', 'app:user:reset-password']];
        yield 'two-factor enabled' => ['user/two-factor-enabled', ['name' => 'Alex'], ['authenticator app', 'https://example.test/profile']];
        yield 'two-factor disabled' => ['user/two-factor-disabled', ['name' => 'Alex'], ['no longer uses an authenticator app']];
        yield 'login notification' => ['user/login-notification', ['name' => 'Alex', 'ip' => '203.0.113.10', 'userAgent' => 'TestAgent/1.0', 'occurredAt' => new \DateTimeImmutable('2026-10-21 08:30:00 UTC')], ['203.0.113.10', 'TestAgent/1.0', '2026-10-21 08:30 UTC', 'https://example.test/platform?tab=notifications']];
        yield 'weekly overview needing attention' => ['user/dmarc/weekly-overview', ['overview' => WeeklyOverviewFixture::needingAttention(), 'recipient' => 'weekly@example.test'], ['NEEDS ATTENTION', '10,649', '1,187 messages failed DMARC', 'carried a valid DKIM signature for mailer.example', '2 addresses, most of them from 198.51.100.10', 'They came from 203.0.113.61', 'started reporting', 'https://example.test/domains/0192e0c4-0000-7000-8000-000000000001', 'compared with Oct 5–11', 'every Tuesday', 'weekly@example.test', 'could not set up an encrypted connection in 25 of 5,025 sessions', '25 of 1,025 failed', '4 failure reports arrived', 'example.org (3), unknown domain (1)', 'https://example.test/failure-reports']];
        yield 'weekly overview without issues' => ['user/dmarc/weekly-overview', ['overview' => WeeklyOverviewFixture::healthy(), 'recipient' => 'weekly@example.test'], ['NO ISSUES THIS WEEK', 'nothing that failed it was delivered', 'https://example.test/dashboard', 'an encrypted connection in all 900 sessions']];
        yield 'weekly overview with receiver overrides' => ['user/dmarc/weekly-overview', ['overview' => WeeklyOverviewFixture::healthyWithOverrides(), 'recipient' => 'weekly@example.test'], ['NO ISSUES THIS WEEK', 'your policies are enforced', 'Receivers still delivered 12 that failed', 'Based on 57 aggregate reports, compared with Oct 5–11.']];
        yield 'weekly overview of a first week' => ['user/dmarc/weekly-overview', ['overview' => WeeklyOverviewFixture::firstWeek(), 'recipient' => 'weekly@example.test'], ['1 message that failed DMARC reached receivers, possibly from subdomains, which its policy leaves open (sp=none).', 'It came from 203.0.113.9.', 'An sp=quarantine policy stops this for subdomains.', 'no reports the week before', 'p=reject, sp=none', 'Based on 1 aggregate report from google.com,']];
        yield 'weekly overview with a blocked service and a quiet domain' => ['user/dmarc/weekly-overview', ['overview' => WeeklyOverviewFixture::blockedServiceAndQuietDomain(), 'recipient' => 'weekly@example.test'], ['50 messages failed DMARC and were still delivered, because its policy covers only 25% of mail.', 'Receivers quarantined them.', 'They came from 3 addresses, most of them from 203.0.113.7 (Hosting, Poland).', 'example.net sent no reports.', 'reports covered 500 messages from it', 'p=quarantine, pct=25']];
        yield 'notification' => ['notification/notification', ['notification' => new Notification(NotificationEvent::DOMAIN_INACTIVE, NotificationSeverity::WARNING, 'example.com is gone from DNS', 'Three checks found nothing.', [['label' => 'Domain', 'value' => 'example.com']], '/domains/example.com')], ['example.com is gone from DNS', 'Three checks found nothing.', 'Domain: example.com', 'https://example.test/domains/example.com', 'https://example.test/platform?tab=notifications']];
        yield 'account email without a name' => ['user/password-change', ['name' => null], ['Hi,']];
        yield 'weekly overview with changes and a failing mailbox' => ['user/dmarc/weekly-overview', ['overview' => WeeklyOverviewFixture::changesAndAFailingMailbox(), 'recipient' => 'weekly@example.test'], ['A MAILBOX CANNOT BE READ', 'p=quarantine (was p=none)', 'up 5.0 points', 'DMARCo cannot read the mailbox "Reports", so some reports may be missing', 'DMARCo cannot read the mailbox "Reports", which may be why', 'https://example.test/domains/0192e0c4-0000-7000-8000-000000000003', 'DMARCo 0.11 is out.', 'https://github.com/dmarcoapp/dmarcoapp#upgrading', 'The week also brought 2 failure reports and 3 TLS reports.', 'Weeks run Monday to Sunday in UTC', 'https://example.test/platform?tab=intake']];
        yield 'weekly overview without reports and with failing mailboxes' => ['user/dmarc/weekly-overview', ['overview' => WeeklyOverviewFixture::withoutReportsAndAFailingMailbox(), 'recipient' => 'weekly@example.test'], ['NO REPORTS THIS WEEK', 'cannot read the mailboxes "Reports" and "Backup", which is the likely reason', 'https://example.test/platform?tab=intake']];
        yield 'weekly overview without reports' => ['user/dmarc/weekly-overview', ['overview' => WeeklyOverviewFixture::withoutReports(), 'recipient' => 'weekly@example.test'], ['NO REPORTS THIS WEEK', 'rua=mailto:postbox-token@aggregate-reports.example.test']];
    }

    /**
     * @param array<string, mixed> $context
     * @param list<string>         $expectedText
     */
    #[DataProvider('emails')]
    public function testEmailRendersInTheSharedLayout(string $template, array $context, array $expectedText): void
    {
        $email = new TemplatedEmail()
            ->to('alex@example.test')
            ->subject('Test subject')
            ->htmlTemplate('emails/'.$template.'.html.twig')
            ->textTemplate('emails/'.$template.'.txt.twig')
            ->context($context)
        ;

        self::render($email);

        $html = (string) $email->getHtmlBody();
        $text = (string) $email->getTextBody();

        $logo = $email->getAttachments();
        self::assertCount(1, $logo);
        self::assertInstanceOf(DataPart::class, $logo[0]);
        self::assertSame('logo.png', $logo[0]->getFilename());
        self::assertSame('inline', $logo[0]->getDisposition());
        self::assertStringContainsString('src="cid:'.$logo[0]->getContentId().'"', $html);

        self::assertStringContainsString('Sent by DMARCo at <a href="https://example.test"', $html);
        self::assertStringEndsWith("Sent by DMARCo at https://example.test\n", $text);

        foreach ($expectedText as $snippet) {
            self::assertStringContainsString($snippet, $text);
        }
    }

    public function testTemplatesUseNoDeprecatedSyntax(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get('twig');
        \assert($twig instanceof Environment);

        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $templates = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/templates/emails', \FilesystemIterator::SKIP_DOTS));
            foreach ($templates as $file) {
                \assert($file instanceof \SplFileInfo);
                if (str_ends_with($file->getFilename(), '.twig')) {
                    $name = substr($file->getPathname(), \strlen(\dirname(__DIR__, 2).'/templates/'));
                    $twig->compileSource($twig->getLoader()->getSourceContext($name));
                }
            }
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations);
    }

    public function testHealthyWeekDoesNotClaimNothingFailingWasDelivered(): void
    {
        $email = new TemplatedEmail()
            ->to('alex@example.test')
            ->subject('Test subject')
            ->htmlTemplate('emails/user/dmarc/weekly-overview.html.twig')
            ->textTemplate('emails/user/dmarc/weekly-overview.txt.twig')
            ->context(['overview' => WeeklyOverviewFixture::healthyWithOverrides(), 'recipient' => 'weekly@example.test'])
        ;

        self::render($email);

        self::assertStringNotContainsString('nothing that failed', (string) $email->getHtmlBody());
        self::assertStringNotContainsString('Nothing that failed', (string) $email->getHtmlBody());
        self::assertStringNotContainsString('nothing that failed', (string) $email->getTextBody());
    }

    public function testWordsFollowTheData(): void
    {
        $firstWeek = self::renderWeekly(WeeklyOverviewFixture::firstWeek());
        // Each label once: "no reports the week before the week before" was a bug.
        self::assertSame(4, substr_count($firstWeek, 'no reports the week before'));
        self::assertStringNotContainsString('the week before the week before', $firstWeek);
        self::assertDoesNotMatchRegularExpression('/(?<![\d,])1 (messages|aggregate reports)/', $firstWeek);
        self::assertStringContainsString('1 message that failed', $firstWeek);

        // The service's mail was all quarantined, so the delivered failures
        // did not come from it.
        $blocked = self::renderWeekly(WeeklyOverviewFixture::blockedServiceAndQuietDomain());
        self::assertStringNotContainsString('Some of them came from a sending service', $blocked);
    }

    public function testWeeklyOverviewHtmlShowsChangesAndIntakeTrouble(): void
    {
        $email = new TemplatedEmail()
            ->to('alex@example.test')
            ->subject('Test subject')
            ->htmlTemplate('emails/user/dmarc/weekly-overview.html.twig')
            ->textTemplate('emails/user/dmarc/weekly-overview.txt.twig')
            ->context(['overview' => WeeklyOverviewFixture::changesAndAFailingMailbox(), 'recipient' => 'weekly@example.test'])
        ;

        self::render($email);

        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('p=quarantine (was p=none)', $html);
        self::assertStringContainsString('▲ 5.0 pts', $html);
        self::assertStringContainsString('the mailbox &quot;Reports&quot;, so some reports may be missing', $html);
        self::assertStringContainsString('href="https://example.test/domains/0192e0c4-0000-7000-8000-000000000003"', $html);
        self::assertStringContainsString('DMARCo 0.11 is out.', $html);
        self::assertStringContainsString('The week also brought 2 failure reports and 3 TLS reports.', $html);
    }

    public function testWeeklyOverviewListsEveryThingToLookAt(): void
    {
        // The dashboard does not repeat them, so the email cannot point there.
        $text = self::renderWeekly(WeeklyOverviewFixture::manyDomainsNeedingAttention(12));

        self::assertStringContainsString('12. Failing mail was still delivered as d12.example.', $text);
        self::assertStringContainsString('They came from 203.0.113.12.', $text);
        self::assertStringContainsString('And 2 more in the dashboard.', $text, 'The domains beyond ten are on the dashboard.');
        self::assertSame(1, substr_count($text, 'more in the dashboard'));
    }

    public function testWeeklyOverviewEscapesNamesFromWhois(): void
    {
        $email = new TemplatedEmail()
            ->to('alex@example.test')
            ->subject('Test subject')
            ->htmlTemplate('emails/user/dmarc/weekly-overview.html.twig')
            ->textTemplate('emails/user/dmarc/weekly-overview.txt.twig')
            ->context(['overview' => WeeklyOverviewFixture::needingAttention(), 'recipient' => 'weekly@example.test'])
        ;

        self::render($email);

        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('Mail &lt;Service&gt; Inc', $html);
        self::assertStringNotContainsString('Mail <Service> Inc', $html);
        self::assertStringContainsString('Hosting &amp; Co', $html);
        self::assertStringContainsString('Mail <Service> Inc', (string) $email->getTextBody());
    }

    private static function renderWeekly(WeeklyOverview $overview): string
    {
        $email = new TemplatedEmail()
            ->to('alex@example.test')
            ->subject('Test subject')
            ->htmlTemplate('emails/user/dmarc/weekly-overview.html.twig')
            ->textTemplate('emails/user/dmarc/weekly-overview.txt.twig')
            ->context(['overview' => $overview, 'recipient' => 'weekly@example.test'])
        ;

        self::render($email);

        return (string) $email->getTextBody();
    }

    private static function render(TemplatedEmail $email): void
    {
        self::bootKernel();
        $renderer = self::getContainer()->get('twig.mime_body_renderer');
        \assert($renderer instanceof BodyRenderer);
        $renderer->render($email);
    }
}
