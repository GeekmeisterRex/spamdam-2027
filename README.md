# SpamDam 2027

Disposable email addresses for your own domain. Give every website its own
address (`disp1000@spamdam.example.com`, `disp1001@...`), have mail forwarded
to your real inbox, and switch an address off the moment it starts getting spam.
When an address is closed you can choose to drop its mail silently, or to send
the sender a one-time "flare" link so a real person can still reach you.

This is a rewrite of SpamDam 0.03 (2002), which is kept for reference in
[`legacy/`](legacy/). It keeps the same features and data model, and targets a
current **Postfix + Apache 2.4 + MySQL/MariaDB** server with **PHP 8.1+**.

## What changed from 0.03

| Area | 0.03 (2002) | 2027 |
|---|---|---|
| Mail delivery | sendmail aliases file rebuilt via `sudo` from the web UI, then smrsh | Postfix looks addresses up in MySQL; a `pipe(8)` transport runs `bin/spamdam-filter` as an unprivileged user. No aliases file, no sudo |
| Unknown addresses | Accepted, then forwarded to the admin | Rejected during SMTP (`550`), no backscatter |
| Shell use | Sender headers interpolated into shell commands | No shell anywhere; sendmail is called with an argument array and validated addresses |
| SQL | String-built queries everywhere | PDO prepared statements only |
| Login | MD5 hash stored in a cookie, plus a trusted `id` cookie | `password_hash()` (bcrypt/argon2), server-side sessions, `HttpOnly`/`Secure`/`SameSite` cookies, CSRF tokens on every form, login throttling |
| Password reset | Anyone could reset anyone's password to a random one by email | One-hour single-use reset link |
| Authorization | Address pages trusted the `fid` in the URL | Every query is scoped to the logged-in owner; admin pages check the role |
| Flare links | Daily cookie from Perl `rand()` | 256-bit random token, only its SHA-256 stored, limited uses and lifetime |
| Flare form | Sender/subject went into mail headers unchecked | Validated, no header injection, honeypot, `Reply-To` instead of a spoofed `From` |
| Autoreplies | Sent to whatever `From:` said, every time | RFC 3834: to the envelope sender only, from `<>`, never to lists/bulk/auto mail, once per sender per week, daily cap |
| Expiry | Stored but never enforced | Expired addresses drop mail |
| Hit counter | Broken (`DATE = NOW()` never matched) | Atomic upsert per address per day |
| Forwarded mail | Hand-rolled MIME rewriting that could corrupt messages | Original content is wrapped untouched; a small footer part is added alongside |
| Logs | World-readable per-user files, optionally with full message bodies | Database table, per-address level (none/stats/headers/spool), automatic retention |
| Templates | Unescaped output | Everything escaped; strict Content-Security-Policy |

## Layout

```
bin/spamdam-filter   Postfix pipe delivery agent
bin/spamdam          CLI: create-admin, migrate-legacy, maintenance
config/              spamdam.example.php -> copy to spamdam.php
deploy/apache/       Apache vhost
deploy/postfix/      main.cf / master.cf snippets and lookup tables
public/              Web root (index.php front controller, CSS, JS)
src/                 Application code (namespace SpamDam\)
sql/schema.sql       Database schema
templates/           HTML templates
tests/               PHPUnit tests (unit + integration against MySQL)
legacy/              The original 2002 code, for reference only
```

## Recommended Apache modules

The vhost in [`deploy/apache/spamdam.conf`](deploy/apache/spamdam.conf) uses these.

**Required**

| Module | Why |
|---|---|
| `mod_rewrite` | Sends every request that isn't a real file (CSS/JS) to `public/index.php`, which gives clean URLs like `/addresses/12/edit`; also redirects HTTP to HTTPS. (If you'd rather not use mod_rewrite for routing, `mod_dir`'s `FallbackResource /index.php` does the same front-controller job.) |
| `mod_proxy` + `mod_proxy_fcgi` | Runs PHP through PHP-FPM instead of `mod_php`. |
| `mpm_event` | The modern threaded MPM; works with PHP-FPM (mod_php forces prefork). |
| `mod_setenvif` | Needed by Debian's `php8.x-fpm` Apache conf. |
| `mod_ssl` | HTTPS. Session cookies are `Secure` and use the `__Host-` prefix, so the site must be served over TLS. |
| `mod_headers` | HSTS, Content-Security-Policy, `X-Content-Type-Options`, `Referrer-Policy`, etc. |
| `mod_reqtimeout` | Slow-request (slowloris) protection. Usually on by default. |

**Recommended**

| Module | Why |
|---|---|
| `mod_http2` | HTTP/2 for faster page loads. |
| `mod_remoteip` | If Apache sits behind a proxy or CDN, so login throttling sees real client IPs. |
| `mod_security2` + OWASP Core Rule Set | A web application firewall in front of the login and flare forms. Start in detection-only mode. |

On Debian/Ubuntu:

```sh
a2dismod php8.3 mpm_prefork 2>/dev/null
a2enmod mpm_event proxy proxy_fcgi setenvif ssl http2 headers rewrite reqtimeout
a2enconf php8.3-fpm
```

## Installing

Assumes Debian/Ubuntu, install path `/opt/spamdam`, disposable domain
`spamdam.example.com` with its MX pointing at this server.

1. **Packages:** `apt install apache2 php8.3-fpm php8.3-mysql php8.3-mbstring mariadb-server postfix postfix-mysql composer`
2. **Code:** clone to `/opt/spamdam`, then `composer install --no-dev -o`.
3. **System user** for the mail filter: `adduser --system --group --no-create-home spamdam`
4. **Database:**
   ```sql
   CREATE DATABASE spamdam CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'spamdam'@'localhost' IDENTIFIED BY '...';
   GRANT SELECT, INSERT, UPDATE, DELETE ON spamdam.* TO 'spamdam'@'localhost';
   CREATE USER 'spamdam_postfix'@'localhost' IDENTIFIED BY '...';
   GRANT SELECT (address) ON spamdam.addresses TO 'spamdam_postfix'@'localhost';
   ```
   then `mysql spamdam < sql/schema.sql`.
5. **Config:** `cp config/spamdam.example.php config/spamdam.php`, edit it, then
   `chown root:spamdam config/spamdam.php && chmod 640 config/spamdam.php` and add
   the PHP-FPM user (e.g. `www-data`) to the `spamdam` group.
6. **First admin:** `bin/spamdam create-admin --username=you --email=you@your-real-mail.example`
7. **Postfix:** copy `deploy/postfix/{transport,virtual,recipients.cf}` to
   `/etc/postfix/spamdam/`, edit, `postmap` the two hash tables, add the
   `main.cf` and `master.cf` snippets, then `postfix reload`.
   Test with `postmap -q disp1000@spamdam.example.com proxy:mysql:/etc/postfix/spamdam/recipients.cf`.
8. **Apache:** copy `deploy/apache/spamdam.conf` to `/etc/apache2/sites-available/`,
   get a certificate (`certbot --apache`), `a2ensite spamdam`, `systemctl reload apache2`.
9. **Cron:** `15 3 * * * spamdam /opt/spamdam/bin/spamdam maintenance` (trims old logs and tokens).

### Moving from SpamDam 0.03

```sh
bin/spamdam migrate-legacy --legacy-dsn='mysql:host=localhost;dbname=spamdam_old' \
    --legacy-user=olduser --legacy-password=...
```

This copies users, admin rights, addresses, stats and the address counter.
Old MD5 passwords keep working and are upgraded to modern hashes on each
user's first login. Afterwards remove the old aliases include from sendmail.

## Deliverability notes

- Forwarded mail is re-sent with the envelope sender `mail.bounce_address`, so
  SPF passes at your inbox. Because a footer is added, the original DKIM
  signature no longer verifies; mail from domains with a strict DMARC policy
  (`p=reject`) may be rejected or junked by your inbox provider. Set
  `mail.add_footer => false` to keep messages byte-for-byte (the subject tag
  also breaks DKIM if it's signed, so turn off `mail.tag_subject` too), or
  forward to a mailbox on this same server.
- Sign SpamDam's own mail (flare replies, reset links) with OpenDKIM for the
  disposable domain and publish SPF for it.

## Development

```sh
composer install
vendor/bin/phpunit
```

Integration tests need a MySQL/MariaDB database they can wipe; by default
`spamdam_test` with user `spamdam_test`/`test` (see `phpunit.xml.dist`). They
use a fake sendmail (`tests/fixtures/fake-sendmail`) and PHP's built-in server.
