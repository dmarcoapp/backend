<?php

declare(strict_types=1);

namespace App\Service\IpLookup;

/**
 * The sending services known by the names their outgoing servers have in
 * reverse DNS. Only a name that resolves back to the address is matched, so
 * a server cannot take a service's name by setting its own reverse DNS.
 */
final class SendingServices
{
    /**
     * The domain the servers' names end in, and the service.
     */
    private const array SERVICES = [
        'amazonses.com' => 'Amazon SES',
        'emailsrvr.com' => 'Rackspace Email',
        'exacttarget.com' => 'Salesforce Marketing Cloud',
        'google.com' => 'Google',
        'hubspotemail.net' => 'HubSpot',
        'icloud.com' => 'Apple iCloud',
        'mail-europe.com' => 'Proton Mail',
        'mailchannels.net' => 'MailChannels',
        'mailgun.net' => 'Mailgun',
        'mailin.fr' => 'Brevo',
        'mailjet.com' => 'Mailjet',
        'mandrillapp.com' => 'Mailchimp Transactional',
        'mcdlv.net' => 'Mailchimp',
        'mcsv.net' => 'Mailchimp',
        'me.com' => 'Apple iCloud',
        'messagingengine.com' => 'Fastmail',
        'mimecast.com' => 'Mimecast',
        'mtasv.net' => 'Postmark',
        'outlook.com' => 'Microsoft',
        'pphosted.com' => 'Proofpoint',
        'proton.ch' => 'Proton Mail',
        'protonmail.ch' => 'Proton Mail',
        'rsgsv.net' => 'Mailchimp',
        'salesforce.com' => 'Salesforce',
        'secureserver.net' => 'GoDaddy',
        'sender-sib.com' => 'Brevo',
        'sendgrid.net' => 'SendGrid',
        'sendinblue.com' => 'Brevo',
        'silu.net' => 'Apple iCloud',
        'smtp2go.com' => 'SMTP2GO',
        'smtpcorp.com' => 'SMTP2GO',
        'sp1-brevo.net' => 'Brevo',
        'sp2-brevo.net' => 'Brevo',
        'sparkpostmail.com' => 'SparkPost',
        'yahoo.com' => 'Yahoo',
        'zdsys.com' => 'Zendesk',
        'zendesk.com' => 'Zendesk',
        'zoho.com' => 'Zoho Mail',
        'zoho.eu' => 'Zoho Mail',
        'zohomail.com' => 'Zoho Mail',
    ];

    /**
     * The service a server of this name belongs to, or null.
     */
    public static function byHostname(string $hostname): ?string
    {
        $labels = explode('.', strtolower(rtrim($hostname, '.')));
        // The longest known domain the name ends in wins.
        for ($i = 0, $n = count($labels) - 1; $i < $n; ++$i) {
            $service = self::SERVICES[implode('.', array_slice($labels, $i))] ?? null;
            if (null !== $service) {
                return $service;
            }
        }

        return null;
    }
}
