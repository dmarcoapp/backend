<p align="center">
  <img src=".github/logo.svg" alt="" width="80" height="80">
</p>

<h1 align="center">DMARCo Backend</h1>

<p align="center">
  Self-hosted DMARC report processing: the API, the workers, and the pipeline
  behind DMARCo.
</p>

<p align="center">
  <a href="LICENSE"><img alt="License: Apache-2.0" src="https://img.shields.io/badge/license-Apache--2.0-blue.svg"></a>
  <a href="https://github.com/dmarcoapp/backend/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/dmarcoapp/backend/actions/workflows/ci.yml/badge.svg"></a>
  <a href="https://github.com/dmarcoapp/backend/pkgs/container/backend"><img alt="Container image" src="https://img.shields.io/badge/ghcr.io-dmarcoapp%2Fbackend-1f6feb"></a>
</p>

> [!IMPORTANT]
> **Start at [dmarcoapp/dmarcoapp](https://github.com/dmarcoapp/dmarcoapp).**
> That repository installs all of DMARCo with one command: this backend and the
> dashboard. It is also the issue tracker for the whole project, so
> [report anything that goes wrong there](https://github.com/dmarcoapp/dmarcoapp/issues/new/choose),
> including problems in this component. What follows is one component's source,
> for people working on it.

This is the part of DMARCo that turns DMARC reports into data you can query: a
Symfony API, the workers behind it, the database model, the schedulers, and the
report processing pipeline.

Reports reach it three ways. The worker reads them from mailboxes over IMAP,
uploads arrive through the API with a key, and a mail gateway can post them as
a signed webhook. DMARCo's own gateway,
[`dmarcoapp/mail-inbound`](https://github.com/dmarcoapp/mail-inbound), is
retired, and the webhook stays for the installs that still run it and for
gateways of your own. See [Report intake](#report-intake).

## Overview

```text
mailbox, read over IMAP  ----.
upload with an API key   ----+--> backend -> Valkey queue -> worker -> PostgreSQL
mail gateway's webhook   ----'                                      -> REST API
```

Services in the Docker stack:

- `php`: Symfony API served by FrankenPHP/Caddy
- `worker`: Symfony Messenger consumer for async report processing and scheduled
  work
- `database`: PostgreSQL
- `valkey`: cache, locks, and the message queues

## Features

- Reports read from any number of mailboxes over IMAP, with TLS and a checked
  certificate
- Reports uploaded through the API with revocable keys, as XML or JSON, gzip,
  or zip
- Signed inbound webhook for a mail gateway, carrying the report XML
- Report archives unpacked within size limits counted while unpacking, and XML
  with a document type refused
- DMARC aggregate reports read under RFC 7489 and RFC 9990, tolerant of the
  ways reporters stray from the schemas; a record without a readable source IP
  or count is left out, and the rest of the report is kept
- A report read from XML that is not well-formed is marked, and a later copy
  of it with more records takes its place
- SMTP TLS reports (RFC 8460) read from the same mailboxes and uploads
- DMARC failure reports (RFC 6591) read from the mailboxes and kept whole, with
  the message that failed
- Async processing of reports, report records, domains, and source IP data
- REST API under `/v1`, with OpenAPI documentation at `/v1/doc`
- The records of the reports a filter selects exported as CSV or JSON, and
  the TLS and failure reports a filter selects the same way
- Prometheus metrics, off until switched on, behind a metrics token
- An MCP endpoint for AI assistants, off until switched on, with read-only or
  read-and-change access by MCP token or OAuth 2.1
- One operator account, created from the command line, with login, refresh
  tokens, and logout
- Optional two-factor authentication with an authenticator app
- Dashboard, notification, platform settings, and sender blocklist APIs
- Notifications kept for the dashboard, and sent on by kind to email, ntfy,
  Discord, or a signed webhook
- Settings that are not infrastructure kept in the database, with the secrets
  among them encrypted
- Scheduled mailbox reads, DNS checks of the domains reports name, deletion of
  reports past the retention window, the weekly overview, and cleanup

## Requirements

- Docker and Docker Compose v2
- Optional: an SMTP provider, for notification emails
- Optional: a mailbox reachable over IMAP with TLS, where DMARC reports arrive

The application targets the PHP and Symfony versions declared in
`composer.json`.

## Get started

Clone the repository and start the development stack:

```bash
git clone https://github.com/dmarcoapp/backend.git
cd backend
docker compose build --pull
docker compose up --wait
```

The API is then on `http://localhost:8080`, and its OpenAPI documentation on
`http://localhost:8080/v1/doc`. The container entrypoint waits for PostgreSQL
and runs Doctrine migrations automatically.

Generate local JWT keys if `config/jwt/private.pem` and `config/jwt/public.pem`
do not exist:

```bash
docker compose exec php bash -lc "bin/console lexik:jwt:generate-keypair --overwrite --no-interaction"
```

Create the account:

```bash
docker compose exec php bash -lc "bin/console app:user:create"
```

Stop the stack:

```bash
docker compose down --remove-orphans
```

## Configuration

Default values live in `.env`. Put local and production overrides in real
environment variables or uncommitted `.env.local` / `.env.prod.local` files. Do
not commit production secrets.

Important settings:

| Variable | Purpose |
| --- | --- |
| `APP_SECRET` | Symfony application secret |
| `APP_ENCRYPTION_KEY` | 64 hexadecimal characters, from `openssl rand -hex 32`; encrypts the secrets kept in the database |
| `APP_FRONTEND_URL` | Frontend URL used in emails and links |
| `CORS_ALLOW_ORIGIN` | Allowed browser origins for the API |
| `DATABASE_URL` | PostgreSQL connection URL |
| `MESSENGER_ASYNC_HIGH_TRANSPORT_DSN` | High-priority Messenger transport, a Valkey stream |
| `MESSENGER_ASYNC_LOW_TRANSPORT_DSN` | Low-priority Messenger transport, a Valkey stream |
| `REDIS_DSN` | Valkey cache provider (Valkey speaks the Redis protocol) |
| `LOCK_DSN` | Symfony Lock backend |
| `JWT_SECRET_KEY` / `JWT_PUBLIC_KEY` / `JWT_PASSPHRASE` | JWT signing key configuration |

### Settings kept in the database

Report retention, IP lookups, the update check, the display time zone, outgoing
mail, the sender address, and the report domain are set on the dashboard's
Platform page, through `/v1/platform/settings`, and kept in the database. The
SMTP password is stored encrypted with `APP_ENCRYPTION_KEY`. Without that key it
cannot be read, and has to be entered again.

The display time zone is an IANA name, such as `Europe/Budapest`, and only
changes how the dashboard shows dates and times: the API returns them in UTC,
whatever it is. `bin/console app:platform:timezone` prints it, and
`bin/console app:platform:timezone Europe/Budapest` sets it.

The update check asks GitHub, at most once a day and only while it is on, for
the latest backend and dashboard releases. `/v1/platform/version` returns them
with the running version, which the release image takes from its tag
(`APP_VERSION`, `dev` for any other build). A failed check is tried again after
six hours.

Until `APP_ENCRYPTION_KEY` is set, these settings come from the environment
variables that held them before: `MAILER_DSN`, `APP_EMAIL_SENDER_ADDRESS`,
`APP_REPORT_RETENTION_DAYS`, `APP_IP_LOOKUP_ENABLED`,
`APP_DMARC_AGGREGATE_REPORT_EMAIL_RECEIVER_DOMAIN`, and
`APP_INBOUND_REPORT_EMAIL_WEBHOOK_SECRET`. A webhook secret taken over this way
switches the API and its webhook on, so the gateway keeps working. Once there is
a key, the
image runs `bin/console app:platform:import-env` on every start. It takes over
the variables an operator set, never the defaults committed in `.env`, and never
overwrites a setting already made. From then on the variables are ignored, and
`--format=json` lists the ones that can go.

## Report intake

Reports come in three ways, side by side if need be. The domain a report is
about comes from the report itself, so any of them can carry any domain.

### Mailboxes over IMAP

Mailboxes are added on the dashboard's Platform page, through
`/v1/platform/intake/mailboxes`, or with `bin/console app:intake:mailbox:add`,
which reads the password from `DMARCO_MAILBOX_PASSWORD` or a hidden prompt.
Passwords are stored encrypted with `APP_ENCRYPTION_KEY`.

The worker reads each mailbox on its own schedule, every 15 minutes by default:

- Only TLS and STARTTLS, with the certificate checked. STARTTLS that the server
  does not take up ends the attempt before the password is sent.
- Messages are found by UID from where the last read stopped, and fetched
  without marking them read. The first read goes back 30 days by default.
- A message that is not a report is never touched. Every report attached to a
  message is read, and the email is marked read, moved, marked deleted, or left
  alone once all of them are stored. DMARCo never expunges.
- At most 100 messages per read, none over 10 MB.
- After five failed reads in a row a mailbox is tried hourly.

The API has a switch of its own on the Platform page, and so do its two
endpoints, the upload endpoint and the webhook. An endpoint takes reports only
while it and the API are both switched on.

### Upload endpoint

With the upload endpoint switched on, a report file goes to:

```text
POST /v1/intake/reports
Authorization: Bearer dmarco_<key>
```

The body is the report: XML, or the gzip or zip it came in, at most 10 MB. The
answer is `202` when it is stored, `200` when it was stored before, and `422`
with the reason when it is not a report. `X-Report-From`, `X-Report-Recipient`,
and `X-Report-Filename` are recorded when given. Keys are made and revoked on
the Platform page, or with `bin/console app:intake:api-key:create`. Only a hash
of each key is kept. While the endpoint is off, it answers `404`.

### Webhook

With the webhook switched on and a secret set, the backend accepts reports from
a mail gateway at the address below. Otherwise it answers `503`, which the
gateway takes as a reason to keep the report and try again later. The endpoint
is:

```text
POST /v1/intake/webhook
```

Gateways set up before 0.5 post to `/v1/webhook/inbound_report_email`, which
answers the same way.

The request must include these headers:

- `X-Timestamp`: Unix epoch seconds
- `X-Signature`: `sha256=<hex>`

Signature:

```text
HMAC_SHA256(timestamp + "." + raw_body, webhook secret)
```

Example payload:

```json
{
  "email_id": "f00dad2064a5c04ad0ef367abe88f46d778d361069036fc59e10bba10b0a8fb1",
  "created_at": "2026-06-03T18:45:00.000Z",
  "from": "reports@example.net",
  "to": ["report-address-token@example.com"],
  "message_id": "<report-20260603@example.net>",
  "attachments": [
    {
      "filename": "example.net!example.com!1717372800!1717459199.xml",
      "content_type": "application/xml",
      "content": "H4sIAAAAAAAAA7Ox..."
    }
  ]
}
```

Message handling:

- The webhook verifies the HMAC signature before dispatching work.
- The first recipient address must be the webhook's report address.
- Blocklist rules can reject reports by sender address.
- The first attachment carries the report XML in `content`, gzip-compressed and
  base64-encoded, at most 8 MB once unpacked. One that cannot be unpacked gets
  `422`, so the sender keeps it.
- The backend currently processes normalized `.xml` report attachments.
- The XML is validated against the DMARC aggregate report schema before it is
  stored and processed.

`dmarcoapp/mail-inbound`, retired with `0.4` as its last release, posts here
once its `WEBHOOK_URL` points to this endpoint and both sides have the same
secret. Until `APP_ENCRYPTION_KEY`
is set, the secret is `APP_INBOUND_REPORT_EMAIL_WEBHOOK_SECRET`.

## SMTP TLS reports

A domain that publishes a `_smtp._tls` TXT record with a `rua` address asks
sending servers to report whether they could deliver to it over TLS. The
reports are JSON, usually gzip-compressed, and DMARCo reads them from the same
mailboxes as DMARC reports and from the upload endpoint. Each report is stored
with its policies, their session counts, and the failure details, and the JSON
as it arrived. A report a reporter sends again is stored once.

The API is under `/v1/tls/reports`, and `/v1/tls/reports/export` writes the
reports the list's filters select as CSV or JSON, one row per policy. When the
filters name a policy domain, only that domain's policies are written. The
dashboard API and the weekly overview count the sessions by policy domain. The
sender blocklist applies to TLS reports, and a policy for a blocked domain is
left out. TLS reports are deleted with the
DMARC reports when the retention window runs out.

## Failure reports

DMARC failure reports describe single messages that failed DMARC, as the
receiver saw them. DMARCo reads them from the mailboxes: a message with a
`message/feedback-report` part whose `Feedback-Type` is `auth-failure`, also when
it was forwarded as an attachment. A mailbox read stores the whole report email,
the headers and often the body of the message that failed included, and the
fields of the feedback report. Exim writes its failure reports as plain text,
without that part; DMARCo reads those too, and takes their fields only from the
text before the copy of the failed message's headers.

A failure report can hold personal data, such as the recipient's address and
the content of the message. Reports are deleted with the DMARC reports when the
retention window runs out, or by hand. The API is under
`/v1/dmarc/failure-reports`, and `/v1/dmarc/failure-reports/{id}/raw` returns
the report email as `message/rfc822`. `/v1/dmarc/failure-reports/export` writes
the reports the list's filters select as CSV or JSON, one row per report,
without the headers and body of the message that failed. The dashboard API and
the weekly overview count the reports by domain. The sender and domain
blocklists apply.

## Metrics

`GET /v1/metrics` returns metrics in the Prometheus text format. It is off
until `metricsEnabled` is switched on through `/v1/platform/settings`, which the
dashboard's Platform page does under Monitoring, and it answers `404` while it
is off. Prometheus sends a metrics token, `dmarco_metrics_...`, as a Bearer
token. There is one token at a time: `POST /v1/platform/metrics-token` makes or
replaces it and shows it once, and `DELETE` revokes it. Only a hash of it is
kept. A request without the token gets `401`.

Every metric is a gauge. The report numbers cover the last seven full days in
UTC, so they do not grow forever. The ones ending in `_yesterday` cover the
last full day alone, which an alert notices a day after a change rather than a
week:

| Metric | Labels | What it is |
| --- | --- | --- |
| `dmarco_info` | `version` | The running backend version |
| `dmarco_update_available` | `latest_version` | `1` when a newer release is out, only while the update check is on |
| `dmarco_domains` | | Domains DMARCo has received DMARC reports for |
| `dmarco_domain_active` | `domain` | `0` once three checks over three days found the domain gone from DNS |
| `dmarco_domain_policy` | `domain`, `policy`, `subdomain_policy` | The DMARC policy the domain publishes; the value is its `pct=` |
| `dmarco_reports` | `type` | Reports of each type: `aggregate`, `tls`, or `failure` |
| `dmarco_report_last_received_timestamp_seconds` | `type` | When the latest report of each type arrived |
| `dmarco_last_report_received_timestamp_seconds` | | The same as `type="aggregate"` above |
| `dmarco_dmarc_messages` | `domain`, `result` | Messages in DMARC reports, `pass` or `fail` |
| `dmarco_dmarc_messages_failed_delivered` | `domain` | Messages that failed DMARC and were delivered all the same |
| `dmarco_dmarc_messages_quarantined_or_rejected` | `domain` | Messages receivers quarantined or rejected |
| `dmarco_dmarc_messages_yesterday` | `domain`, `result` | `dmarco_dmarc_messages` for yesterday |
| `dmarco_dmarc_messages_failed_delivered_yesterday` | `domain` | `dmarco_dmarc_messages_failed_delivered` for yesterday |
| `dmarco_tls_sessions` | `domain`, `result` | SMTP TLS sessions, `successful` or `failed` |
| `dmarco_failure_reports` | `domain` | Failure reports received |
| `dmarco_mailbox_up` | `mailbox` | Whether the last read of a mailbox succeeded |
| `dmarco_mailbox_consecutive_failures` | `mailbox` | Failed reads since the last one that succeeded |
| `dmarco_mailbox_last_success_timestamp_seconds` | `mailbox` | When a mailbox was last read |
| `dmarco_queue_messages` | `queue` | Messages waiting in `async`, `async_low`, and `failed` |

Aggregate and TLS reports count by the day they began, failure reports by the
day they arrived. A mailbox that is switched off has no series at all, so an
alert on `absent()` fires when you switch one off.

Some alerts worth having:

```yaml
groups:
  - name: dmarco
    rules:
      - alert: DmarcoMailboxDown
        expr: dmarco_mailbox_up == 0
        for: 1h
      - alert: DmarcoNoAggregateReports
        expr: time() - dmarco_report_last_received_timestamp_seconds{type="aggregate"} > 2 * 86400
      - alert: DmarcoDomainGoneFromDns
        expr: dmarco_domain_active == 0
      - alert: DmarcoFailedQueue
        expr: dmarco_queue_messages{queue="failed"} > 0
      - alert: DmarcoUpdateAvailable
        expr: dmarco_update_available == 1
```

## MCP endpoint

AI assistants reach the reports through the Model Context Protocol, over
Streamable HTTP, at `/v1/mcp`. It is off until `mcpEnabled` is switched on
through `/v1/platform/settings`, which the dashboard's Platform page does under
AI Access. While it is off, the endpoint, the OAuth endpoints, and their
metadata answer `404`.

Every caller has one of two kinds of access. Read only gives the tools that
read domains, reports, senders, report intake, and the blocklist. Read and
change adds `check_domain`, `poll_mailbox`, `add_blocklist_entry`, and
`remove_blocklist_entry`. No tool deletes reports or changes settings.

An assistant signs in in one of two ways:

- An MCP token, `dmarco_mcp_...`, as a Bearer token. Tokens are made and
  revoked on the Platform page, or with `bin/console app:mcp:token:create`.
  Only a hash of each is kept.
- OAuth 2.1, which claude.ai uses for custom connectors. A request without a
  valid token gets `401`, and its `WWW-Authenticate` header points to the
  protected resource metadata (RFC 9728), at
  `/.well-known/oauth-protected-resource/v1/mcp`. The authorization server
  metadata (RFC 8414) is at `/.well-known/oauth-authorization-server`. Apps
  register themselves at `/v1/oauth/register` (RFC 7591) as public clients,
  with redirect URIs on `https` with a domain name, or on `http` with a
  loopback address. They send the operator to the dashboard's `/oauth/authorize`
  under `APP_FRONTEND_URL`. That page, signed in, checks the request and sends
  the operator's answer through `/v1/oauth/authorization`. PKCE with `S256` is
  required.
  Tokens come from `/v1/oauth/token`: access tokens last an hour, and each
  refresh token works once. A connection unused for 90 days ends, and so does
  one whose refresh token is used a second time. Connected apps are listed and
  disconnected through `/v1/platform/mcp/connections`.

The addresses in the metadata are built from the request. Served under a path,
such as `/api`, the backend learns it from `X-Forwarded-Prefix`, and the
metadata moves with it, to
`/.well-known/oauth-protected-resource/api/v1/mcp`. Clients look for it at the
root of the host, though, so the proxy has to send `/.well-known/oauth-*` to the
backend with the same prefix header, as the `Caddyfile` of
[`dmarcoapp/dmarcoapp`](https://github.com/dmarcoapp/dmarcoapp) does.

Each client address gets 600 requests an hour to the MCP endpoint, counted
before the token is checked, and the token endpoint shares that count.
Registration takes 20 an hour from one address, an IPv6 `/64` counting as one,
and 100 an hour in all.

## Notifications

Everything DMARCo has to say is kept as a notification, listed through
`/v1/notifications` and kept for a year. `/v1/notifications/summary` counts the
unseen ones, which the dashboard shows as a badge.

| Kind | When |
| --- | --- |
| `weekly_overview` | Every Tuesday, about the week before |
| `mailbox_failing` | A mailbox failed to be read three times in a row |
| `mailbox_recovered` | A mailbox that kept failing was read again |
| `domain_inactive` | A domain had no DNS records on three checks over three days |
| `login_unusual` | A sign-in with the password from an address the account has not used before |
| `password_changed` | The password was changed |
| `two_factor_enabled`, `two_factor_disabled` | The authenticator app was turned on or off |

Channels send the first four kinds on, each the kinds ticked for it. They are
managed through `/v1/platform/notifications/channels`, and
`/v1/platform/notifications/channels/{id}/test` sends a sample right away:

- Email, to the account's address or another one, when outgoing mail is set up
- [ntfy](https://ntfy.sh), on ntfy.sh or your own server, with an access token
  or a username and password if the topic needs one
- Discord, through a channel's webhook URL
- A webhook of your own, signed with a secret if you give one

The settings of every channel but email to the account's address are stored
encrypted with `APP_ENCRYPTION_KEY`, so they need it. Sending happens on the
worker. A service that is busy or out of reach is tried four times in all, over
about 35 minutes, and the outcome is kept on the notification and on the
channel.

The account security kinds never go to a channel, which may be shared. They are
emailed to the account's address, when outgoing mail is set up, and shown on the
dashboard. They only inform, with nothing to confirm: if it was someone else,
the operator changes the password on the profile page, which signs out every
other session, or with `app:user:reset-password` on the server. A token refresh is not
a sign-in, and raises nothing.

A webhook gets a `POST` with a JSON body:

```json
{
  "body": "DMARCo failed to read it 3 times in a row. ...",
  "createdAt": "2026-12-07T20:03:27+00:00",
  "event": "mailbox_failing",
  "facts": [{"label": "Mailbox", "value": "Reports"}],
  "id": "01a2521a-a48c-788c-95a8-f3982db08887",
  "severity": "warning",
  "title": "Mailbox \"Reports\" cannot be read",
  "url": "https://dmarc.example.com/platform?tab=intake",
  "version": 1
}
```

`severity` is `info`, `warning`, or `critical`. A test from the dashboard says
`test` as its `event`. The headers name the event in `X-DMARCo-Event` and the
notification in `X-DMARCo-Delivery`, the same on every retry. With a secret,
`X-DMARCo-Signature` is `sha256=` and the hex HMAC-SHA256 of the
`X-DMARCo-Timestamp` value, a period, and the raw body. Check it against the
raw body, and refuse old timestamps:

```php
$expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
$valid = hash_equals($expected, $signature) && abs(time() - (int) $timestamp) < 300;
```

Any `2xx` answer counts as delivered. Redirects are not followed.

## Production

For a complete, ready-made installation, including the dashboard, use
[`dmarcoapp/dmarcoapp`](https://github.com/dmarcoapp/dmarcoapp). It ships a
Docker Compose stack and an installer that wires the components together and
sets up how reports come in.

Prebuilt images are published to `ghcr.io/dmarcoapp/backend` on every GitHub
release, tagged with the release version and `latest`. To use them instead of a
local build, override the image in a Compose file:

```yaml
services:
    php:
        image: ghcr.io/dmarcoapp/backend:latest
    worker:
        image: ghcr.io/dmarcoapp/backend:latest
```

Build and run the production image yourself:

```bash
docker compose -f compose.yaml -f compose.prod.yaml build --pull --no-cache
SERVER_NAME=:80 \
APP_SECRET='<secure random value>' \
POSTGRES_PASSWORD='<secure random value>' \
APP_ENCRYPTION_KEY='<openssl rand -hex 32>' \
APP_FRONTEND_URL='https://dash.example.com' \
CORS_ALLOW_ORIGIN='^https://dash\.example\.com$' \
docker compose -f compose.yaml -f compose.prod.yaml up -d --wait
```

The supplied compose file binds the HTTP service to `127.0.0.1:8080` by default.
For a public deployment, either place the app behind a reverse proxy or override
the published ports. If exposing FrankenPHP/Caddy directly with automatic TLS,
publish ports `80`, `443`, and `443/udp`, then set `SERVER_NAME` to the public
API hostname.

Before exposing the service:

- Replace all default secrets and credentials.
- Generate deployment-specific JWT keys.
- Configure PostgreSQL and Valkey for durable production use. Valkey holds the
  message queues, so keep its append-only file on.
- Set up outgoing mail on the dashboard's Platform page if you want
  notification emails.
- Restrict `CORS_ALLOW_ORIGIN` to trusted frontend origins.
- Add a mailbox or an API key on the Platform page, so reports have a way in.
- If you run a mail gateway, confirm it signs its webhook requests.
- Confirm workers are running with `docker compose ps`.

The `docker_prod.sh` wrapper runs Docker Compose with `compose.yaml`,
`compose.prod.yaml`, and `.env`:

```bash
./docker_prod.sh up -d --wait
```

## Development

Run project commands inside the PHP container:

```bash
docker compose exec php bash -lc "vendor/bin/phpunit"
docker compose exec php bash -lc "vendor/bin/php-cs-fixer fix --dry-run"
docker compose exec php bash -lc "vendor/bin/psalm"
```

Common console commands:

```bash
docker compose exec php bash -lc "bin/console app:user:create"
docker compose exec php bash -lc "bin/console app:user:reset-password"
docker compose exec php bash -lc "bin/console app:user:disable-two-factor"
docker compose exec php bash -lc "bin/console app:email:process-bulk"
docker compose exec php bash -lc "bin/console app:dmarc:report:process-bulk"
docker compose exec php bash -lc "bin/console app:dmarc:domain:process-bulk"
docker compose exec php bash -lc "bin/console app:dmarc:domain:process-new"
docker compose exec php bash -lc "bin/console app:dmarc:report:delete-expired"
docker compose exec php bash -lc "bin/console app:dmarc:record:fill-hostnames"
docker compose exec php bash -lc "bin/console app:weekly-overview:send"
docker compose exec php bash -lc "bin/console app:utils:ip-lookup 8.8.8.8"
docker compose exec php bash -lc "bin/console app:intake:mailbox:list"
docker compose exec php bash -lc "bin/console app:intake:mailbox:test <name>"
docker compose exec php bash -lc "bin/console app:intake:mailbox:poll <name>"
docker compose exec php bash -lc "bin/console app:intake:api-key:create <name>"
docker compose exec php bash -lc "bin/console app:platform:import-env"
docker compose exec php bash -lc "bin/console app:platform:timezone Europe/Budapest"
```

`bin/console list app` shows them all.

Most mailbox tests need a real IMAP server, and are skipped without one. The
STARTTLS tests run against a fake server of their own. This starts GreenMail
with a certificate from a throwaway CA, which the tests trust through
`openssl.cafile`:

```bash
tests/Integration/Imap/start-greenmail.sh var/imap-test dmarco-backend_default
docker compose run --rm --no-deps --entrypoint "" \
  -v "$PWD/var/imap-test:/imap-test:ro" -e APP_ENV=test \
  -e IMAP_TEST_HOST=dmarco-greenmail -e IMAP_TEST_API=http://dmarco-greenmail:8080 \
  php php -d openssl.cafile=/imap-test/ca.pem vendor/bin/phpunit --group imap
docker rm -f dmarco-greenmail
```

Generate migrations only with Symfony Maker:

```bash
docker compose exec php bash -lc "bin/console make:migration"
```

## Useful files

- `compose.yaml`: base Docker Compose stack
- `compose.override.yaml`: development overrides
- `compose.prod.yaml`: production image build overrides
- `.env`: committed defaults
- `.env.local`: uncommitted local overrides
- `config/packages/messenger.yaml`: async queue configuration
- `frankenphp/Caddyfile`: FrankenPHP/Caddy server configuration

## Related projects

- [`dmarcoapp/dmarcoapp`](https://github.com/dmarcoapp/dmarcoapp): ready-made
  Docker Compose stack and installer for the full application
- [`dmarcoapp/dashboard`](https://github.com/dmarcoapp/dashboard): web UI for
  reviewing DMARC aggregate reports
- [`dmarcoapp/mail-inbound`](https://github.com/dmarcoapp/mail-inbound): the
  mail gateway that received report email on port 25, retired in favor of
  mailboxes read over IMAP

## License

Licensed under the Apache License, Version 2.0. See [`LICENSE`](LICENSE) and
[`NOTICE`](NOTICE).
