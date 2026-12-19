# Changelog

## 2027.0 (unreleased)

Complete rewrite of SpamDam 0.03 (2002) for Postfix, Apache 2.4, PHP 8 and MySQL/MariaDB.
See [README](README.md#what-changed-from-003) for the full comparison.

**Upgrade note:** coming from 0.03, follow [docs/UPGRADING.md](docs/UPGRADING.md#from-spamdam-003-2002).
The mail system changes from sendmail to Postfix, and address expiry is now enforced.

### Install location moved to /usr/local (December 2026)

- The default install directory is now `/usr/local/spamdam` instead of `/opt/spamdam`, in the Apache vhost (`deploy/apache/spamdam.conf`), the Postfix pipe transport (`deploy/postfix/master.cf.snippet`) and all docs.
- SpamDam 0.03 also defaulted to `/usr/local/spamdam`. Upgrading from it on the same server, move the old tree aside first, as described in [UPGRADING.md step 2](docs/UPGRADING.md#steps).
- **Action needed** only if you already installed this rewrite under `/opt/spamdam`: move it (`mv /opt/spamdam /usr/local/spamdam`), then update `DocumentRoot` and `<Directory>` in your Apache site, the `argv=` path in Postfix `master.cf`, and the path in `/etc/cron.d/spamdam` (plus `SPAMDAM_CONFIG` or a PHP-FPM pool setting, if you set one to an `/opt` path). `grep -rn /opt/spamdam /etc` finds what's left. Reload Apache, PHP-FPM and Postfix (`postfix reload`).

### Verified senders for "address closed" replies (December 2026)

- Flare-link replies now only go to senders that this server verified with SPF (for the sender's exact domain) or DKIM (for the sender's domain or a parent of it), read from `Authentication-Results` headers with your own authserv-id. Replies to forged senders (backscatter) could get the server blocklisted.
- **Action needed:** set up OpenDKIM and OpenDMARC (or rspamd), the new `header_checks` file and `mail.authserv_id`, as in [INSTALL.md step 7](docs/INSTALL.md#7-postfix). Until then, no replies are sent; the log shows `discarded-unverified`.

### Security hardening (December 2026)

- Reserved role names can't be claimed with any `mail.recipient_delimiter` extension (`postmaster-x@` when the delimiter is `-`), not only with `+`.
- When an admin changes a user's forwarding address, the old address gets a notice, as it does when users change it themselves.
- Changing or resetting a password now also cancels pending forwarding-address changes and open reset links. Before, someone who knew the old password could request a change to their own inbox and still confirm it after the owner reset the password.
- Users get an email at their current address when their password is changed or reset (by them or an admin), when a new forwarding address is requested, and when it is confirmed.
- `X-SpamDam-*` headers that arrive with a message are removed before forwarding, so senders can't fake `X-SpamDam-Address`.
- The PHP version is no longer sent in `X-Powered-By`: the app removes the header, the Apache vhost unsets it for normal responses too (`Header always unset` alone only covers errors), and the install guide sets `expose_php = Off`.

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
