# Configuration reference

SpamDam reads one PHP file that returns an array. By default it is
`config/spamdam.php` in the install directory; set the `SPAMDAM_CONFIG`
environment variable to use another path. Start from
[`config/spamdam.example.php`](../config/spamdam.example.php).

The file contains the database password, so keep it private:

```sh
chown root:spamdam /opt/spamdam/config/spamdam.php
chmod 640 /opt/spamdam/config/spamdam.php
```

## Settings

| Key | Default | Meaning |
|---|---|---|
| `db.dsn` | (required) | PDO DSN, e.g. `mysql:host=localhost;dbname=spamdam;charset=utf8mb4`, or `mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=spamdam;charset=utf8mb4`. |
| `db.user`, `db.password` | (required) | The `spamdam` MySQL account. |
| `base_url` | (required) | Public URL of the web UI, no trailing slash. Used in footers, flare links and reset links. |
| `domains` | (required) | List of disposable domains. Users can only create addresses on these, and Postfix must route them to SpamDam. |
| `mail.sendmail_path` | `/usr/sbin/sendmail` | Postfix's sendmail binary. |
| `mail.from_address` | (required) | `From:` of flare auto-replies, flare messages and password-reset mail. Should be deliverable (see `deploy/postfix/virtual`). |
| `mail.from_name` | `SpamDam` | Display name for the address above. |
| `mail.bounce_address` | (required) | Envelope sender for forwarded mail and system mail, so bounces come back to you and SPF passes. |
| `mail.add_footer` | `true` | Add a small text part with "Sent to …", an edit link and the description. Breaks the sender's DKIM signature; see [Important notes](NOTES.md#forwarding-dkim-and-dmarc). |
| `mail.tag_subject` | `true` | Prefix the subject with `[SD:local@domainlabel]`, as 0.03 did. |
| `mail.flare_max_uses` | `3` | How many messages one flare link can send. |
| `mail.flare_ttl_days` | `7` | How long a flare link works. |
| `mail.autoreply_daily_cap` | `50` | Most "address closed" replies one address sends per day. |
| `mail.autoreply_interval_days` | `7` | A given sender gets at most one "address closed" reply per address in this many days. |
| `security.login_max_attempts` | `5` | Failed logins allowed per account in the window (an IP gets four times this). |
| `security.login_window_minutes` | `15` | Throttling window. |
| `security.session_idle_minutes` | `60` | Users are logged out after this much inactivity. |
| `security.cookie_secure` | `true` | Keep `true` in production. Only set `false` for local development over plain HTTP. |
| `retention.delivery_log_days` | `90` | `bin/spamdam maintenance` deletes log rows older than this. |
| `retention.raw_message_days` | `14` | Full messages stored by `spool` logging are removed after this many days (the log row stays). |

## Per-address settings (in the web UI)

| Setting | Values | Effect |
|---|---|---|
| When mail arrives | Forward / Bounce with form / Drop | `active`, `webform` or `disabled` in the database. |
| Expires on | date or empty | After this date the address behaves as Drop. |
| Logging | Nothing / Count and summary / Summary and headers / Full messages | `none`, `stats`, `headers`, `spool`. Hit counts are always kept. |
| Description | text | Shown in the list and in the forwarded-mail footer. |

## Users

Each user has a forwarding address (their real inbox), an address **prefix**
and a **domain**. New addresses are suggested as `<prefix><number>@<domain>`
using one shared counter, as in 0.03. Users may change the part before the @.
Regular users are limited to their own domain when it is one of `domains`; otherwise, and for admins, any configured domain can be picked.
