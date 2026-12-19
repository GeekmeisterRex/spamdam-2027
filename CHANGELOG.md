# Changelog

## 2027.0 (unreleased)

Complete rewrite of SpamDam 0.03 (2002) for Postfix, Apache 2.4, PHP 8 and MySQL/MariaDB.
See [README](README.md#what-changed-from-003) for the full comparison.

**Upgrade note:** coming from 0.03, follow [docs/UPGRADING.md](docs/UPGRADING.md#from-spamdam-003-2002).
The mail system changes from sendmail to Postfix, and address expiry is now enforced.

### PHP 8.6 compatibility (December 2026)

- Tested on PHP 8.6.1 and 8.3 with MariaDB 12.3 and Apache 2.4.72; all tests pass.
- The web UI no longer changes `session.sid_length`, `session.sid_bits_per_character` or `session.use_only_cookies`. PHP 8.4+ deprecates this, and with `display_errors` on the notice broke every page. Session IDs are now PHP's default 128-bit IDs.
- PHPUnit upgraded from 10.5 (no longer supported) to 12.5. The suite now fails on deprecations, notices and warnings.

### Security and bug fixes from the December 2026 review

- Role names (`admin@`, `postmaster@`, `hostmaster@`, `webmaster@`, `abuse@`, ...) can't be created as disposable addresses.
- A forwarded message is never forwarded twice when logging fails afterwards.
- Mail to `address+extension@` is delivered to `address@` instead of being bounced (`mail.recipient_delimiter`).
- Changing or resetting a password logs the user out of every other session (new column `users.session_version`).
- Forwarding addresses can't be on a SpamDam domain (admin form and `create-admin` too), and the pipe transport uses the `D` flag for loop protection.
- Users must confirm a new forwarding address by email (new table `email_changes`).
- `migrate-legacy` validates rows, skips and reports bad ones, and stores old MD5 hashes wrapped in bcrypt.
- Flare links stop working when the address is no longer set to "bounce with form" or has expired.
- Users whose domain was removed from `domains` can no longer pick any domain.
- Login timing no longer reveals which accounts exist on PHP 8.4+, headers written as `Name : value` are recognised, oversized messages are bounced rather than forwarded cut short, and `spool` logging skips very large messages.
- Optional separate MySQL account for the mail filter (`db_filter`).
