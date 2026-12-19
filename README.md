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
| Unknown addresses | Accepted, then forwarded to the admin | Rejected during SMTP (`550`), no backscatter. `address+anything@` reaches `address@` |
| Role addresses | Any user could take `admin@`, `postmaster@` and so on | Reserved: nobody can create them, so certificate-authority and operator mail can't be captured |
| Shell use | Sender headers interpolated into shell commands | No shell anywhere; sendmail is called with an argument array and validated addresses |
| SQL | String-built queries everywhere | PDO prepared statements only |
| Login | MD5 hash stored in a cookie, plus a trusted `id` cookie | `password_hash()` (bcrypt), server-side sessions, `HttpOnly`/`Secure`/`SameSite` cookies, CSRF tokens on every form, login throttling. Changing or resetting a password logs the user out everywhere else |
| Forwarding address | Changed instantly, could point back at SpamDam | A new address must be confirmed by a link sent to it, can't be on a SpamDam domain, and Postfix's `D` flag catches loops |
| Password reset | Anyone could reset anyone's password to a random one by email | One-hour single-use reset link |
| Authorization | Address pages trusted the `fid` in the URL | Every query is scoped to the logged-in owner; admin pages check the role |
| Flare links | Daily cookie from Perl `rand()` | 256-bit random token, only its SHA-256 stored, limited uses and lifetime |
| Flare form | Sender/subject went into mail headers unchecked | Validated, no header injection, honeypot, `Reply-To` instead of a spoofed `From` |
| Autoreplies | Sent to whatever `From:` said, every time | RFC 3834: to the envelope sender only, from `<>`, never to lists/bulk/auto mail, once per sender per week, daily cap |
| Expiry | Stored but never enforced | Expired addresses drop mail, and their flare links stop working |
| Hit counter | Broken (`DATE = NOW()` never matched) | Atomic upsert per address per day, recorded once the message is handled, so retries don't double count and a logging error never causes a second delivery |
| Old passwords | Unsalted MD5 | Imported MD5 hashes are wrapped in bcrypt and replaced at each user's next login |
| Forwarded mail | Hand-rolled MIME rewriting that could corrupt messages | Original content is wrapped untouched; a small footer part is added alongside |
| Logs | World-readable per-user files, optionally with full message bodies | Database table, per-address level (none/stats/headers/spool), automatic retention |
| Templates | Unescaped output | Everything escaped; strict Content-Security-Policy |

## Layout

```
bin/spamdam-filter   Postfix pipe delivery agent
bin/spamdam          CLI: create-admin, migrate-legacy, maintenance
config/              spamdam.example.php -> copy to spamdam.php
docs/               Requirements, install, upgrade, configuration, notes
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

## Documentation

| Document | What's in it |
|---|---|
| [Requirements](docs/REQUIREMENTS.md) | Software versions, PHP extensions, Apache modules, DNS, accounts and permissions |
| [Installation](docs/INSTALL.md) | Step-by-step setup of MySQL, Postfix, Apache/PHP-FPM, the first admin and cron, plus a test checklist |
| [Upgrading](docs/UPGRADING.md) | Moving from SpamDam 0.03 (data import and sendmail-to-Postfix cutover), and updating between new releases |
| [Configuration](docs/CONFIGURATION.md) | Every setting in `config/spamdam.php` and the per-address options |
| [Important notes](docs/NOTES.md) | How mail flows, the security model, DKIM/DMARC and forwarding, privacy and logs, backups, known limitations, troubleshooting |
| [Changelog](CHANGELOG.md) | Release history and upgrade notes |

### Quick start

For a test box with Postfix, Apache, PHP 8.1+ and MariaDB already installed:

```sh
git clone https://github.com/GeekmeisterRex/spamdam-2027.git /usr/local/spamdam && cd /usr/local/spamdam
composer install --no-dev -o
mysql -e 'CREATE DATABASE spamdam CHARACTER SET utf8mb4' && mysql spamdam < sql/schema.sql
cp config/spamdam.example.php config/spamdam.php   # then edit it
bin/spamdam create-admin --username=you --email=you@your-inbox.example
```

Then add the Postfix and Apache pieces from [`deploy/`](deploy/) as described in [INSTALL.md](docs/INSTALL.md).

## Important

- **HTTPS is required** for the web UI. Login cookies are `Secure`.
- **Mail to unknown addresses is refused at SMTP time.** Make sure every disposable domain is in both `domains` (config) and `relay_domains` (Postfix).
- **Match Postfix's `recipient_delimiter`** with `mail.recipient_delimiter` (Debian and Ubuntu use `+`), so `disp1000+shop@` is delivered instead of bounced.
- **Merge the Postfix snippets, don't paste them over** existing `smtpd_recipient_restrictions`, or you lose your current spam checks.
- **Address expiry is enforced now** (0.03 ignored it). Check expiry dates when upgrading.
- **Forwarded mail is modified** (subject tag and footer), which breaks the original DKIM signature. Turn both off if mail from strict-DMARC senders goes missing. See [the notes](docs/NOTES.md#forwarding-dkim-and-dmarc).
- **Run `bin/spamdam maintenance` daily.** Without it, logs, stored messages and expired links are never trimmed.
- **Never deploy `legacy/`.** It is the 2002 code, kept only for reference, and it is exploitable.

## Development

```sh
composer install
vendor/bin/phpunit
```

The test suite uses PHPUnit 12, so it needs PHP 8.3 or newer (production
installs with `--no-dev` still run on 8.1+). It fails on any PHP deprecation,
notice or warning, so running it on a new PHP release shows what needs fixing.

Integration tests need a MySQL/MariaDB database they can wipe; by default
`spamdam_test` with user `spamdam_test`/`test` (see `phpunit.xml.dist`). Set the
`SPAMDAM_TEST_DSN`, `SPAMDAM_TEST_USER` and `SPAMDAM_TEST_PASSWORD` environment
variables to use another database, for example `mysql:host=127.0.0.1;...` for a
server in a container. They use a fake sendmail (`tests/fixtures/fake-sendmail`)
and PHP's built-in server.
The migration tests also need `pdo_sqlite`, which stands in for the old 0.03 database.
