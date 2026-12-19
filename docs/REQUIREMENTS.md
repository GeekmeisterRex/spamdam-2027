# Requirements

## Server software

| Component | Supported | Notes |
|---|---|---|
| OS | Any Linux with the packages below | Instructions use Debian 12 / Ubuntu 24.04 paths. |
| PHP | **8.1 or newer** (tested on 8.3 and 8.6; 8.3+ recommended, since 8.1 and 8.2 no longer get security fixes) | CLI for the mail filter and tools, PHP-FPM for the web UI. The test suite (PHPUnit 12) needs PHP 8.3+. |
| PHP extensions | `pdo_mysql`, `mbstring` (mbregex/Oniguruma not needed; it is deprecated in PHP 8.6) | `posix` is optional (hides the password prompt in `bin/spamdam create-admin`). `curl` and `pdo_sqlite` are only needed to run the test suite. |
| Composer | 2.x | Installs the autoloader (no runtime libraries are required). |
| Database | **MySQL 8.0+** or **MariaDB 10.6+** (tested on 10.11) | InnoDB and `utf8mb4`. Uses `ON DUPLICATE KEY UPDATE`, `LAST_INSERT_ID(expr)` and column-level `GRANT`, so other databases are not supported. |
| MTA | **Postfix 3.x** with the MySQL lookup table (`postfix-mysql` package) | Uses `relay_domains`, `transport_maps`, `proxy:mysql:` and a `pipe(8)` transport. Its `recipient_delimiter` must match `mail.recipient_delimiter`, and its `message_size_limit` should stay below `mail.max_message_bytes` (30 MB). Sendmail/Exim are no longer supported. |
| Web server | **Apache 2.4** with PHP-FPM | Any web server that can send all requests to `public/index.php` will work; only Apache config is provided. |
| TLS certificate | Required for the web UI | Session cookies are `Secure` with the `__Host-` prefix, so the site must be served over HTTPS. Let's Encrypt (`certbot`) works. |

## Apache modules

Required: `mpm_event`, `proxy`, `proxy_fcgi`, `setenvif`, `ssl`, `headers`, `rewrite`, `reqtimeout`.

Recommended: `http2`, `remoteip` (only when behind a proxy or CDN), `security2` with the OWASP Core Rule Set.

What each one is for is explained in the [README](../README.md#recommended-apache-modules).

## DNS and network

- An **MX record** for each disposable domain pointing at this server, and port 25 reachable from the internet.
- An **SPF record** for each disposable domain that allows this server, e.g. `v=spf1 mx -all`. SpamDam sends forwarded mail with an envelope sender on that domain.
- Recommended: **DKIM** signing (OpenDKIM) for the disposable domain, and a **DMARC** record.
- For **"address closed" replies** (Bounce with form): **OpenDKIM** and **OpenDMARC** (or rspamd) as Postfix milters, so SpamDam can check that a sender is real before replying. Without them those addresses drop mail silently. See [INSTALL.md step 7](INSTALL.md#7-postfix).
- An **A/AAAA record** for the web UI host name (it can be the same name as the mail domain).
- Outbound port 25 (or a relay host) so Postfix can deliver to users' real inboxes.

## Accounts and permissions

| Account | Used by | Needs |
|---|---|---|
| `spamdam` system user and group | Postfix `pipe` transport runs `bin/spamdam-filter` as this user | Read `/usr/local/spamdam` and `config/spamdam.php`. No shell, no home directory, never root. |
| PHP-FPM pool user (e.g. `www-data`) | Web UI | Member of the `spamdam` group so it can read the config. |
| MySQL `spamdam` | Web UI, CLI, and the filter unless `spamdam_filter` is set up | `SELECT, INSERT, UPDATE, DELETE` on `spamdam.*`. Schema changes are done by an admin account, not this one. |
| MySQL `spamdam_filter` (optional, recommended) | Mail filter, via `db_filter` in the config | Only the tables and columns mail handling needs; GRANTs in [INSTALL step 4](INSTALL.md#4-database). Can't read password hashes or change users. |
| MySQL `spamdam_postfix` | Postfix recipient lookup | `SELECT (address)` on `spamdam.addresses` only. |

## Sizing

SpamDam is light. A 1 vCPU / 1 GB VM handles a household or small team comfortably. The database grows with the mail log: roughly 0.5 KB per message at `stats`, a few KB at `headers`, and the full message size at `spool` (trimmed after `retention.raw_message_days`; messages over `retention.raw_message_max_bytes`, 10 MB by default, aren't stored).
