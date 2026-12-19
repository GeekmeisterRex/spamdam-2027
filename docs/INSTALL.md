# Installing SpamDam

This guide sets up a fresh server. If you're coming from SpamDam 0.03, also
read [UPGRADING.md](UPGRADING.md) before step 9.

Examples use:

| Placeholder | Example |
|---|---|
| Install directory | `/usr/local/spamdam` |
| Disposable mail domain | `spamdam.example.com` |
| Web UI host | `spamdam.example.com` |
| Your admin mailbox | `admin@example.net` |
| PHP version | 8.3 (adjust `php8.3-*` and socket paths for yours) |

Check [REQUIREMENTS.md](REQUIREMENTS.md) first.

## 1. Packages

```sh
apt update
apt install apache2 \
    php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring \
    mariadb-server postfix postfix-mysql composer git certbot python3-certbot-apache
```

When the Postfix installer asks, choose **Internet Site** and give the server's own host name (not the disposable domain).

## 2. Code

```sh
git clone https://github.com/GeekmeisterRex/spamdam-2027.git /usr/local/spamdam
cd /usr/local/spamdam
composer install --no-dev --optimize-autoloader
```

## 3. System user

```sh
adduser --system --group --no-create-home --shell /usr/sbin/nologin spamdam
adduser www-data spamdam        # lets PHP-FPM read the config
chown -R root:spamdam /usr/local/spamdam
chmod -R o-rwx /usr/local/spamdam/config
```

## 4. Database

```sh
mysql <<'SQL'
CREATE DATABASE spamdam CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'spamdam'@'localhost' IDENTIFIED BY 'APP-PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON spamdam.* TO 'spamdam'@'localhost';
SQL
mysql spamdam < /usr/local/spamdam/sql/schema.sql
mysql <<'SQL'
CREATE USER 'spamdam_postfix'@'localhost' IDENTIFIED BY 'POSTFIX-PASSWORD';
GRANT SELECT (address) ON spamdam.addresses TO 'spamdam_postfix'@'localhost';
SQL
```

The column grant must run after the schema exists.

Optional but recommended: give the mail filter its own account, so a bug in
mail handling can't touch passwords or user settings. Then set `db_filter` in
the config (step 5).

```sh
mysql <<'SQL'
CREATE USER 'spamdam_filter'@'localhost' IDENTIFIED BY 'FILTER-PASSWORD';
GRANT SELECT ON spamdam.addresses TO 'spamdam_filter'@'localhost';
GRANT SELECT (id, email, username) ON spamdam.users TO 'spamdam_filter'@'localhost';
GRANT SELECT, INSERT, UPDATE ON spamdam.daily_stats TO 'spamdam_filter'@'localhost';
GRANT INSERT ON spamdam.deliveries TO 'spamdam_filter'@'localhost';
GRANT SELECT, INSERT ON spamdam.flare_tokens TO 'spamdam_filter'@'localhost';
GRANT SELECT, INSERT, UPDATE ON spamdam.autoreplies TO 'spamdam_filter'@'localhost';
SQL
```

## 5. Configuration

```sh
cd /usr/local/spamdam
cp config/spamdam.example.php config/spamdam.php
chown root:spamdam config/spamdam.php
chmod 640 config/spamdam.php
editor config/spamdam.php
```

Set at least `db.*`, `base_url`, `domains`, `mail.from_address` and
`mail.bounce_address`. If you created the `spamdam_filter` account in step 4,
uncomment `db_filter` and put its password there. Set
`mail.recipient_delimiter` to the value `postconf recipient_delimiter` prints
(`''` if it prints nothing). Every setting is described in
[CONFIGURATION.md](CONFIGURATION.md).

## 6. First administrator

```sh
sudo -u spamdam /usr/local/spamdam/bin/spamdam create-admin \
    --username=jay --email=you@your-real-inbox.example
```

It prompts for a password (10 characters or more). `--domain` defaults to the first
entry in `domains` and must be one of them, `--prefix` defaults to `disp`. The
`--email` forwarding address can't be on a SpamDam domain.

## 7. Postfix

```sh
mkdir -p /etc/postfix/spamdam
cp /usr/local/spamdam/deploy/postfix/{transport,virtual,recipients.cf} /etc/postfix/spamdam/
editor /etc/postfix/spamdam/transport      # one line per disposable domain
editor /etc/postfix/spamdam/virtual        # where spamdam@ and spamdam-bounces@ go
editor /etc/postfix/spamdam/recipients.cf  # POSTFIX-PASSWORD from step 4
chgrp postfix /etc/postfix/spamdam/recipients.cf
chmod 640 /etc/postfix/spamdam/recipients.cf
postmap /etc/postfix/spamdam/transport /etc/postfix/spamdam/virtual
```

Then:

- Append [`deploy/postfix/master.cf.snippet`](../deploy/postfix/master.cf.snippet) to `/etc/postfix/master.cf`.
- Merge [`deploy/postfix/main.cf.snippet`](../deploy/postfix/main.cf.snippet) into `/etc/postfix/main.cf`. **Don't paste it over existing settings:** if you already have `relay_domains`, `virtual_alias_maps` or `smtpd_recipient_restrictions`, add to them instead of replacing them, or you lose whatever spam and relay checks were there. List every disposable domain in `relay_domains`.
- Check `postconf recipient_delimiter`. Debian and Ubuntu set it to `+`. Set `mail.recipient_delimiter` in the SpamDam config to the same value (or `''` if it's empty), so mail to `disp1000+shop@` is delivered rather than bounced.
- Check `postconf message_size_limit` (default about 10 MB) is below `mail.max_message_bytes` (30 MB).
- Do **not** put the disposable domain in `mydestination`.

### Sender checks for "address closed" replies

An address set to **Bounce with form** replies to the sender with a flare
link. Spam nearly always has a forged sender, so SpamDam only replies when
this server has verified the sender with SPF or DKIM. Without the setup below,
those addresses still drop mail but never reply.

Install OpenDKIM (checks DKIM signatures) and OpenDMARC (checks SPF itself):

```sh
apt install opendkim opendmarc
```

In `/etc/opendkim.conf` (keep the rest):

```
Mode        v
AuthservID  mx.example.com
Socket      inet:8891@localhost
```

In `/etc/opendmarc.conf`:

```
AuthservID        mx.example.com
SPFSelfValidate   true
SPFIgnoreResults  true
Socket            inet:8893@localhost
```

`SPFIgnoreResults` stops OpenDMARC from believing SPF results that arrived in
the message. Use your mail server's host name for `mx.example.com`, the same
in both files, in `deploy/postfix/header_checks` and in SpamDam's
`mail.authserv_id`.

```sh
cp /usr/local/spamdam/deploy/postfix/header_checks /etc/postfix/spamdam/
editor /etc/postfix/spamdam/header_checks   # your host name
systemctl restart opendkim opendmarc
```

The milter and `header_checks` lines are in `main.cf.snippet`. If you already
have `smtpd_milters` (for example for DKIM signing), add these two to it.
If you use rspamd instead, point `mail.authserv_id` at the authserv-id it
writes, and make sure forged copies of it are removed the same way.

```sh
postfix check && systemctl reload postfix
```

Send yourself a test message and check that its headers have a line like
`Authentication-Results: mx.example.com; spf=pass smtp.mailfrom=...`.

Check the lookup (use an address you created, or any address after step 10):

```sh
postmap -q disp1000@spamdam.example.com proxy:mysql:/etc/postfix/spamdam/recipients.cf   # prints OK
```

## 8. Apache and PHP-FPM

```sh
a2dismod php8.3 mpm_prefork 2>/dev/null || true
a2enmod mpm_event proxy proxy_fcgi setenvif ssl http2 headers rewrite reqtimeout
a2enconf php8.3-fpm
cp /usr/local/spamdam/deploy/apache/spamdam.conf /etc/apache2/sites-available/
editor /etc/apache2/sites-available/spamdam.conf   # ServerName, certificate paths, FPM socket
```

Get a certificate with the webroot method. Debian's default site already serves
`/var/www/html` on port 80, and the SpamDam port-80 vhost keeps serving
`/.well-known/acme-challenge/` from there, so renewals keep working:

```sh
mkdir -p /var/www/html
certbot certonly --webroot -w /var/www/html -d spamdam.example.com
a2ensite spamdam
apachectl configtest && systemctl reload apache2
```

Recommended in `/etc/apache2/conf-available/security.conf`:
`ServerTokens Prod`, `ServerSignature Off`, `TraceEnable Off`.

Stop PHP from announcing its version in an `X-Powered-By` header. Set this in
`/etc/php/8.3/fpm/php.ini` (and `/etc/php/8.3/cli/php.ini` if you like), then
restart PHP-FPM:

```sh
sed -i 's/^expose_php = .*/expose_php = Off/' /etc/php/8.3/fpm/php.ini
systemctl restart php8.3-fpm
curl -sI https://spamdam.example.com/login | grep -i x-powered-by   # prints nothing
```

## 9. Scheduled maintenance

```sh
echo '15 3 * * * spamdam /usr/local/spamdam/bin/spamdam maintenance >/dev/null' > /etc/cron.d/spamdam
```

This trims old log entries and stored messages, expired flare links, password-reset and email-confirmation links, and login attempts. It also wraps any plain MD5 password hashes left from an old import in bcrypt.

## 10. Check it works

1. Open `https://spamdam.example.com/` and log in.
2. Create an address, e.g. `disp1000@spamdam.example.com`.
3. From an outside account, send mail to it. It should arrive in your real inbox with `[SD:disp1000@spamdam]` in the subject.
4. Watch `journalctl -u postfix -f` (or `/var/log/mail.log`). A good delivery logs `relay=spamdam, ... status=sent`.
5. Send to `disp1000+test@spamdam.example.com`. It should arrive the same way (if it bounces, see `mail.recipient_delimiter`).
6. Switch the address to **Bounce with form**, send again, and check that the sender gets the reply with a link.
7. Send to an address that doesn't exist. Postfix should reject it with `550 5.1.1 ... Recipient address rejected`.
8. Try to create `postmaster@spamdam.example.com` in the web UI. It should be refused as reserved.

If something fails, see [Troubleshooting](NOTES.md#troubleshooting).
