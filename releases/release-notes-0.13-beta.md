# php-budget 0.13-beta

This is a **beta pre-release**. Back up the database and configuration before
installing or upgrading. The release uses tag `v0.13-beta` and archive
`php-budget-0.13-beta.tar.gz`.

## Highlights

- You can change a monthly bill's due day without getting a second entry in
  a month you've already paid.
- Deactivating a bill keeps overdue unpaid entries and paid history. Unpaid
  entries due today or later are removed while the bill is inactive.
- The release bundles PHPMailer 7.5.0.
- The README's Nginx example returns a 404 for missing PHP scripts instead of
  passing those requests to PHP-FPM.

## Requirements

- PHP 8.3+ with `pdo_mysql`, `mbstring`, and Argon2 support
- MySQL 5.7+ or MariaDB 10.2+
- Apache with `mod_rewrite`, or Nginx with PHP-FPM and `public/` as the document
  root
- An SMTP relay for reminder emails
- OpenSSL AES-256-GCM and a valid base64 `app_key` decoding to 32 bytes for
  saving SMTP passwords

The tarball bundles production dependencies, so Composer is not required on
the server.

## New installation

1. Extract `php-budget-0.13-beta.tar.gz` on the server.
2. Copy `config.sample.php` to `config.php` and configure the database,
   `base_url`, timezone, and a private random `setup_token`. Create the
   database first if the configured database user cannot do so. Follow the
   sample configuration to set `app_key` before saving SMTP passwords.
3. Point the web server at `public/` (recommended), or use the Apache flat
   deployment documented in the README. Do not deploy flat on Nginx.
4. Open `install.php`, enter the private setup token, and create the first
   administrator account.
5. Remove `setup_token` from `config.php`, set up reminder email and its cron
   job as shown in the README, and optionally delete `public/install.php`.

## Upgrading

There are no special application upgrade steps from 0.12-beta. Back up the
database and `config.php`, then extract `php-budget-0.13-beta.tar.gz` over the
existing installation. The archive excludes `config.php`; keep it and its
existing `app_key` so saved SMTP passwords remain readable.

Schema version stays 9. There are no database migrations, new configuration
keys, requirement changes, forced sign-ins, or token resets. If using Nginx,
update your PHP location to match the README example. If you are upgrading
from an older version, follow the applicable upgrade instructions in the README.
