<?php

declare(strict_types=1);

namespace App\Enum\Notification;

/**
 * What a notification is about.
 */
enum NotificationEvent: string
{
    case WEEKLY_OVERVIEW = 'weekly_overview';
    case MAILBOX_FAILING = 'mailbox_failing';
    case MAILBOX_RECOVERED = 'mailbox_recovered';
    case DOMAIN_INACTIVE = 'domain_inactive';

    // About the account itself. These go to the account's own email address
    // and the dashboard, never to a channel, which may be shared or public.
    case LOGIN_UNUSUAL = 'login_unusual';
    case PASSWORD_CHANGED = 'password_changed';
    case TWO_FACTOR_ENABLED = 'two_factor_enabled';
    case TWO_FACTOR_DISABLED = 'two_factor_disabled';
    // The failures in a row after which a mailbox counts as failing.
    public const int MAILBOX_FAILING_AFTER = 3;

    public function isAccountSecurity(): bool
    {
        return match ($this) {
            self::LOGIN_UNUSUAL, self::PASSWORD_CHANGED, self::TWO_FACTOR_ENABLED, self::TWO_FACTOR_DISABLED => true,
            default => false,
        };
    }

    /**
     * Whether a channel can subscribe to it.
     */
    public function isRoutable(): bool
    {
        return !$this->isAccountSecurity();
    }

    public function label(): string
    {
        return match ($this) {
            self::WEEKLY_OVERVIEW => 'Weekly overview',
            self::MAILBOX_FAILING => 'Mailbox cannot be read',
            self::MAILBOX_RECOVERED => 'Mailbox can be read again',
            self::DOMAIN_INACTIVE => 'Domain gone from DNS',
            self::LOGIN_UNUSUAL => 'Sign-in from a new address',
            self::PASSWORD_CHANGED => 'Password changed',
            self::TWO_FACTOR_ENABLED => 'Authenticator app turned on',
            self::TWO_FACTOR_DISABLED => 'Authenticator app turned off',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::WEEKLY_OVERVIEW => 'What last week\'s reports came down to, every Tuesday.',
            self::MAILBOX_FAILING => 'A mailbox failed to be read '.self::MAILBOX_FAILING_AFTER.' times in a row.',
            self::MAILBOX_RECOVERED => 'A mailbox that kept failing was read again.',
            self::DOMAIN_INACTIVE => 'A domain had no DNS records on three checks over three days.',
            self::LOGIN_UNUSUAL => 'Someone signed in from an address the account has not used before.',
            self::PASSWORD_CHANGED => 'The account password was changed.',
            self::TWO_FACTOR_ENABLED => 'Sign-in now asks for a code from an authenticator app.',
            self::TWO_FACTOR_DISABLED => 'Sign-in no longer asks for a code from an authenticator app.',
        };
    }

    /**
     * What a new channel is subscribed to: the things that need someone to
     * act, not the weekly summary.
     *
     * @return list<self>
     */
    public static function defaultsForNewChannel(): array
    {
        return [self::MAILBOX_FAILING, self::MAILBOX_RECOVERED, self::DOMAIN_INACTIVE];
    }
}
