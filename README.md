# php-budget

A simple self-hosted paycheck budgeting app. Version 0.13-beta.

> **Beta:** releases are currently marked beta — the app works and is in
> daily use, but expect rough edges and back up your database before
> upgrades.

Money is modeled the way a paycheck-to-paycheck budget actually works:
recurring paychecks are allocated to bills. The dashboard shows a rolling
window of upcoming paychecks (14–365 days ahead, your choice; default 90),
what each one pays, and what's left over. Bills get a paid checkbox, nightly email reminders cover anything due
soon or overdue, and a third biweekly check landing in one calendar month is
flagged with a "Wave" badge — the extra check of a three-paycheck month.

There is no bank sync, but paying a bill goes through a single
`markPaid(occurrence, user, source)` seam (`source` is `manual` or `sync`),
so a future sync can plug in without touching the UI.

Download the latest release tarball from the
[Releases page](https://github.com/zermus/php-budget/releases) — it bundles
all dependencies, so Composer is not required on the server.

## Requirements

- PHP 8.3+ with `pdo_mysql` and `mbstring` (and argon2 support, which the
  standard distribution packages include)
- MySQL 5.7+ / MariaDB 10.2+
- Apache (with `mod_rewrite`) or Nginx with PHP-FPM and `public/` as the
  document root
- An SMTP relay for reminder emails (a local Postfix on 127.0.0.1:25 works)
- OpenSSL AES-256-GCM and a valid base64 `app_key` decoding to 32 bytes for
  new SMTP password writes (existing prerequisites, not new requirements)

## Directory layout

```
php-budget/
├── public/            <- document root (index.php, install.php, assets/)
├── src/               <- application code (kept outside the web root)
├── templates/
├── migrations/
├── bin/               <- send_reminders.php cron script
├── vendor/            <- bundled dependencies (PHPMailer)
├── config.sample.php  <- copy to config.php
└── .htaccess          <- flat-deploy shim (Apache only)
```

## Installation

1. Extract `php-budget-0.13-beta.tar.gz` on your server.
2. Copy `config.sample.php` to `config.php` and fill in the database
   credentials, `base_url`, timezone, and a random `setup_token`. Generate one
   with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`. The database user
   needs permission to create the database (or create it yourself first).
   Email is configured later, in the app. Set a valid `app_key` as shown in
   `config.sample.php` before saving SMTP passwords.
3. Point your web server at the app (see Deployment modes below).
4. Open `https://your.site/install.php` in a browser. Enter the private setup
   token from `config.php`; the installer then creates the schema, asks for
   your email and password (the first user account), and can optionally seed
   a starter budget. Without that token, a public visitor cannot claim it.
5. Remove `setup_token` from `config.php`, add the reminder cron entry (shown
   by the installer, see below), then delete `public/install.php` if you like —
   it refuses to reinstall either way.

## Upgrading from 0.12-beta

These steps also apply to 0.11-beta and 0.10-beta. Back up the database and
`config.php`, including the existing `app_key`, before upgrading. Extract
`php-budget-0.13-beta.tar.gz` over the installation while preserving
`config.php` and its existing key; do not replace your configuration with the
sample. The archive excludes `config.php`.

From 0.12-beta there are no special application upgrade steps. Schema version
remains 9, with no new configuration keys, requirement changes, release-wide
forced sign-in, or token reset. If you use Nginx, update its PHP location to
match the example below. If you are coming from an earlier release, review the
applicable upgrade steps and operator guidance below.

## Upgrading from 0.9-beta

Back up the database and `config.php`, including the existing `app_key`, before
upgrading. Extract the new tarball over the installation while retaining
`config.php`; do not replace the key used to read saved SMTP passwords.
Restore `public/install.php` from the archive if you previously deleted it.
Sign in as an administrator, open `install.php`, and run the schema 8 to 9
upgrade. Migration `009_bill_starts_on.php` adds nullable `bills.starts_on`;
existing bills keep their prior behavior. You may delete the installer again
afterward. Existing installations do not need a setup token or new configuration
keys; requirements are unchanged.

Session cookie paths now follow the path in `base_url`. Root installations use
`/`; non-overlapping subdirectory installations have separate cookie paths.
You may need to sign in again after upgrading. Cookie paths are not a security
boundary between applications on the same origin.

Review the schedule-change warning below before editing a pay schedule.

## Upgrade and operator guidance

- Configure the public HTTPS `base_url`. If relying on forwarded scheme metadata,
  set `trusted_proxies` to the exact connecting proxy IPs and configure those
  proxies to overwrite `X-Forwarded-Proto`. Otherwise, leave it unset or empty.
- Set `mail.allowed_smtp_hosts` to the exact SMTP hostnames or IP addresses only
  if you want to restrict relay choices, including for reminder cron. Leave it
  unset or empty to keep existing relay choices unrestricted.
- For new setup, use a private random token of at least 32 bytes as shown in
  `config.sample.php`. Existing installations do not need to set one for upgrades.
- Passwords are limited to 1,024 bytes. Reset longer legacy member passwords
  from Users. If the owner cannot sign in, back up the database and use trusted
  local database administration to replace the owner's `users.password_hash`
  with an Argon2id hash of a new compliant password. Do not edit the email,
  role or ownership. This invalidates existing sessions for that account.

## Deployment modes

**Recommended: document root = `public/`.** Application code, templates,
config, and vendor libraries stay outside the web root. Nginx example:

```nginx
server {
    listen 443 ssl;
    server_name budget.your.website.com;
    root /opt/php-budget/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php-fpm/www.sock;
    }
}
```

**Flat deploy (Apache only):** extract the whole tree into a web directory
(e.g. `/var/www/html/budget/`). The bundled `.htaccess` files rewrite
requests into `public/` and deny access to `src/`, `config.php`, and the
other internals even when rewrite is unavailable. Routing still requires
`mod_rewrite`; keep Apache overrides enabled. Do not deploy flat on Nginx — it does not read `.htaccess`,
so the internals would be exposed.

## Reminder cron

```
0 6 * * * php /path/to/php-budget/bin/send_reminders.php
```

Runs nightly: each user gets one summary email of unpaid bills that are due
within their reminder lead time (Settings, default 1 day) or overdue. No
send-tracking is kept — a bill still unpaid tomorrow simply appears in the
next day's summary. A failed delivery causes the job to exit nonzero after
checking the remaining budgets. Rerunning the job can resend successful deliveries.

## Email

Email is configured in the app: sign in as the account owner and open
**Settings → Email**. There are three transports:

- **SMTP relay** — host, port, encryption, and optional username/password.
  A local Postfix/Sendmail is typically `127.0.0.1`, port `25`, encryption
  **None**. Choosing None disables opportunistic STARTTLS, so relays that
  advertise TLS but can't complete it still work.
- **PHP mail()** — hands off to the server's own sendmail.
- **Log to a file** — appends to `mail.log_path` and sends nothing; useful
  for testing.

**Send test email** sends to the signed-in administrator. The owner can test
unsaved changes; co-administrators can only test the saved profile. Failures
are reported without including SMTP transcripts. Owners and co-admins can
change their own reminder opt-in from Settings.

Operators can set `mail.allowed_smtp_hosts` to a list of exact hostnames or
IP addresses for both web and cron delivery. Omit it or use an empty list
for existing behavior. Include any intended local relay explicitly when
using the list. This filters configured relay names, not DNS results.

The `mail` block in `config.php` provides a server-managed SMTP profile only
when **all** account SMTP fields are NULL. Any account SMTP override selects
an account-only profile: missing values use local host/port 25, no encryption
and no authentication, never server credentials. Configure account profiles
completely. **Compatibility:** older mixed account/server profiles may stop
delivering until reconfigured. Transport and sender fields still fall back
individually; `log_path` remains server-managed.

A blank password retains the saved **account** password only if canonical host,
port, encryption and username are unchanged. Connection changes require a
replacement password for authenticated profiles. To use an unauthenticated
relay, blank the username and explicitly remove the saved password. Save and
test-send use the same validation.

New password storage requires a valid 32-byte base64 `app_key` in `config.php`
and OpenSSL with AES-256-GCM support; unavailable encryption rejects the change
without saving settings. Legacy plaintext remains readable and migrates on
Settings access when encryption is available. Migration failures leave the
stored value intact and recovery controls accessible. Back up the key securely:
if it is lost, restore it or configure a valid key and re-enter the password.
Unreadable saved passwords must be replaced or explicitly cleared; they never
fall back to server passwords. Stored passwords and keys are not shown in Settings.

## Users

The account created by the installer **owns** the budget. From **Users**, an
administrator can add other people who share that same budget:

| Role | Can do |
|---|---|
| Administrator | Everything: bills, allocations, amounts, pay schedule, email settings, users |
| Budgeter | The whole budget — add/edit/remove bills, reassign and split them across paychecks, edit amounts and paycheck income, tick bills paid. No account settings or user management. |
| Bill payer | View the dashboard and tick bills paid |
| Read only | View the dashboard only |

Administrators added this way are co-administrators with the same access as
the owner, with two deliberate exceptions: the owner's account cannot be
edited or removed from the Users page, and no administrator can change or
delete their own account there (change your own password under Settings).

Passwords require at least eight Unicode characters, including a lowercase letter,
an uppercase letter, a digit and a non-letter/non-number character. Unicode
letters, arbitrary punctuation, spaces and other whitespace are allowed; Unicode
letters alone do not count as special characters.

Each user signs in with their own email and password and can change their own
password under Settings. Reminder emails are per-user: switch them on or off
for anyone in the household from the Users page.

## Pay schedules and bills

- **Schedules:** weekly and biweekly repeat from an anchor pay date;
  semimonthly pays on two fixed days of the month; monthly on one. Days past
  the end of a short month clamp to its last day.
- **Wave checks:** with a biweekly schedule, a month containing three
  paychecks gets its third check flagged with a "Wave" badge on the
  dashboard. The badge marks the schedule's extra check — whether it ends up
  with money to spare depends on what gets allocated to it. Semimonthly and
  monthly schedules can never have one.
- **Bills** recur monthly on a day, every N paychecks, or once. An
  every-N-paychecks bill is anchored to the first paycheck it applies to,
  which fixes its phase — e.g. two sets of bills alternating between
  biweekly checks are two anchors one paycheck apart. New and reactivated
  recurring bills start today, without generating earlier overdue dates.
  Ordinary edits do not reset that start date; existing bills retain their
  behavior, and one-time bills can still have overdue dates. Changing a monthly
  due day does not add another occurrence in a month already paid. Deactivating
  a bill removes unpaid entries due today or later, but leaves overdue unpaid
  entries and paid history in place.
- **Schedule-change warning:** reconciliation removes obsolete future unpaid
  paychecks and bill occurrences. Splits, manual assignments, skips and edited
  amounts on those removed dates are discarded; unpaid bills are reallocated
  in full. Paid-protected dates and past history remain, including protected
  checks that no longer land on the new schedule. Saving schedule and default
  income together updates all non-overridden future checks, including dates
  shared by both schedules.
  Overrides created before version 0.7-beta can only be identified when their
  amount differs from the then-current default; equal-to-default legacy
  overrides are indistinguishable from generated values.

## Upgrading from a previous version

Extract the new tarball over the old directory (your `config.php` is never
part of a release). If your schema is older than the release requires, sign in
as an administrator and open `install.php` to apply migrations. Restore the
installer from the archive if deleted. Back up your database and
configuration/key first.
The upgrade button is only offered to a signed-in administrator, so nobody else
can run migrations on your install.

## Security notes

- **Sign-in throttling:** after 5 failed attempts for one email from one IP
  address (or 20 from one IP across all emails) sign-in is refused for 15
  minutes. Behind a reverse proxy, make sure the web server passes the real
  client address through as `REMOTE_ADDR`, or all visitors share one limit.
- **Password changes end other sessions:** changing your password signs out
  every other device on the account, and an administrator resetting a
  user's password signs that user out everywhere.
- **Headers:** every page forbids framing (`X-Frame-Options`, CSP
  `frame-ancestors`) and sends `nosniff` and `Referrer-Policy: same-origin`.
- **SMTP password encryption:** set `app_key` in `config.php` (see
  `config.sample.php`) and enable OpenSSL AES-256-GCM support. These are
  required for new SMTP password writes. A database dump or
  backup then no longer reveals your relay password. The key sits in
  `config.php` alongside the database credentials, so this doesn't protect
  against someone who can read your files. Back the key up: without it a
  saved password can't be read and has to be typed in again.

## License

Apache License 2.0 — see LICENSE. © 2026 Cody Gee.

### Unpaid paycheck carryovers

When the dashboard allocates bills, stored unpaid, non-skipped allocations on
older paychecks move into the latest paycheck dated on or before today. Existing
amounts there merge once; future split portions and paid bills stay put. Original
bill due dates remain unchanged, and unpaid carryovers show a red “carried from”
label. Historical paycheck totals decrease as those unpaid amounts move.

The label retains only the earliest source paycheck date, not an immutable
transfer ledger. Manually reassigning or re-splitting clears that provenance.
Paid carried amounts stay on their payment paycheck on subsequent rollovers.
Payment still applies to the whole occurrence, including all its split portions:
Bills decreases, but Remaining does not increase because the money is allocated.

Only stored allocations carry forward; this does not backfill missing historical
generation. Skipping an entry or deleting its bill can remove it from view.
