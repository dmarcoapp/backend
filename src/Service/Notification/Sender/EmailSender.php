<?php

declare(strict_types=1);

namespace App\Service\Notification\Sender;

use App\Entity\Notification\Notification;
use App\Enum\Notification\NotificationEvent;
use App\Repository\User\UserRepository;
use App\Service\Mailer\PlatformTransport;
use App\Service\Notification\ChannelDeliveryException;
use App\Service\Platform\PlatformSettingsProvider;
use App\Service\Security\UnreadableSecretException;
use App\Service\User\DMARC\WeeklyOverviewMailer;
use App\Service\User\DMARC\WeeklyOverviewProvider;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Emails a notification to the account's address, or to the one the channel
 * names. It is sent right away rather than through the mail queue, so the
 * notification can say whether the mail server took it.
 */
final readonly class EmailSender
{
    public function __construct(
        private PlatformSettingsProvider $settings,
        private UserRepository $users,
        private WeeklyOverviewProvider $weeklyOverviewProvider,
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<string, string> $config
     */
    public function send(array $config, Notification $notification): void
    {
        if (!$this->settings->isMailConfigured()) {
            throw new ChannelDeliveryException('Outgoing mail is not set up.');
        }

        $recipient = $config['address'] ?? $this->users->findAccount()?->getEmail();
        if (null === $recipient || '' === trim($recipient)) {
            throw new ChannelDeliveryException('There is no address to send to.');
        }

        // The weekly overview keeps its own, fuller email. It is built again
        // here, which gives the same week unless a retry runs past Monday.
        $email = NotificationEvent::WEEKLY_OVERVIEW === $notification->getEvent()
            ? WeeklyOverviewMailer::build($recipient, $this->weeklyOverviewProvider->provide())
            : new TemplatedEmail()
                ->to(new Address($recipient))
                ->subject($notification->getTitle())
                ->htmlTemplate('emails/notification/notification.html.twig')
                ->textTemplate('emails/notification/notification.txt.twig')
                ->context(['notification' => $notification])
        ;

        try {
            if (null === new PlatformTransport($this->settings, $this->dispatcher, $this->logger)->send($email)) {
                throw new ChannelDeliveryException('The mail server did not take the email.', retryable: true);
            }
        } catch (UnreadableSecretException $e) {
            throw new ChannelDeliveryException('The stored SMTP password cannot be read with this APP_ENCRYPTION_KEY.', previous: $e);
        } catch (TransportExceptionInterface $e) {
            throw new ChannelDeliveryException($e->getMessage(), retryable: true, previous: $e);
        }
    }
}
