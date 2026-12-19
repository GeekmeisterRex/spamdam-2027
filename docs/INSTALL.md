# Installing SpamDam

This guide sets up a fresh server. If you're coming from SpamDam 0.03, also
read [UPGRADING.md](UPGRADING.md) before step 9.

Examples use:

| Placeholder | Example |
|---|---|
| Install directory | `/opt/spamdam` |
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
git clone https://github.com/GeekmeisterRex/spamdam-2027.git /opt/spamdam
cd /opt/spamdam
composer install --no-dev --optimize-autoloader
```

## 3. System user

```sh
adduser --system --group --no-create-home --shell /usr/sbin/nologin spamdam
adduser www-data spamdam        # lets PHP-FPM read the config
chown -R root:spamdam /opt/spamdam
chmod -R o-rwx /opt/spamdam/config
```

## 4. Database

```sh
mysql <<'SQL'
CREATE DATABASE spamdam CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'spamdam'@'localhost' IDENTIFIED BY 'APP-PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON spamdam.* TO 'spamdam'@'localhost';
SQL
mysql spamdam < /opt/spamdam/sql/schema.sql
mysql <<'SQL'
CREATE USER 'spamdam_postfix'@'localhost' IDENTIFIED BY 'POSTFIX-PASSWORD';
GRANT SELECT (address) ON spamdam.addresses TO 'spamdam_postfix'@'localhost';
SQL
```

The column grant must run after the schema exists.

## 5. Configuration

```sh
cd /opt/spamdam
cp config/spamdam.example.php config/spamdam.php
chown root:spamdam config/spamdam.php
chmod 640 config/spamdam.php
editor config/spamdam.php
```

Set at least `db.*`, `base_url`, `domains`, `mail.from_address` and
`mail.bounce_address`. Every setting is described in
[CONFIGURATION.md](CONFIGURATION.md).

## 6. First administrator

```sh
sudo -u spamdam /opt/spamdam/bin/spamdam create-admin \
    --username=jay --email=you@your-real-inbox.example
```

It prompts for a password (10 characters or more). `--domain` defaults to the first
entry in `domains`, `--prefix` to `disp`.

## 7. Postfix

```sh
mkdir -p /etc/postfix/spamdam
cp /opt/spamdam/deploy/postfix/{transport,virtual,recipients.cf} /etc/postfix/spamdam/
editor /etc/postfix/spamdam/transport      # one line per disposable domain
editor /etc/postfix/spamdam/virtual        # where spamdam@ and spamdam-bounces@ go
editor /etc/postfix/spamdam/recipients.cf  # POSTFIX-PASSWORD from step 4
chgrp postfix /etc/postfix/spamdam/recipients.cf
chmod 640 /etc/postfix/spamdam/recipients.cf
postmap /etc/postfix/spamdam/transport /etc/postfix/spamdam/virtual
```

Then:

- Append [`deploy/postfix/master.cf.snippet`](../deploy/postfix/master.cf.snippet) to `/etc/postfix/master.cf`.
- Merge [`deploy/postfix/main.cf.snippet`](../deploy/postfix/main.cf.snippet) into `/etc/postfix/main.cf`. If you already have `relay_domains`, `virtual_alias_maps` or `smtpd_recipient_restrictions`, add to them instead of replacing them. List every disposable domain in `relay_domains`.
- Do **not** put the disposable domain in `mydestination`.

```sh
postfix check && systemctl reload postfix
```

Check the lookup (use an address you created, or any address after step 10):

```sh
postmap -q disp1000@spamdam.example.com proxy:mysql:/etc/postfix/spamdam/recipients.cf   # prints OK
```

## 8. Apache and PHP-FPM

```sh
a2dismod php8.3 mpm_prefork 2>/dev/null || true
a2enmod mpm_event proxy proxy_fcgi setenvif ssl http2 headers rewrite reqtimeout
a2enconf php8.3-fpm
cp /opt/spamdam/deploy/apache/spamdam.conf /etc/apache2/sites-available/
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

## 9. Scheduled maintenance

```sh
echo '15 3 * * * spamdam /opt/spamdam/bin/spamdam maintenance >/dev/null' > /etc/cron.d/spamdam
```

This trims old log entries and stored messages, expired flare links, reset links and login attempts.

## 10. Check it works

1. Open `https://spamdam.example.com/` and log in.
2. Create an address, e.g. `disp1000@spamdam.example.com`.
3. From an outside account, send mail to it. It should arrive in your real inbox with `[SD:disp1000@spamdam]` in the subject.
4. Watch `journalctl -u postfix -f` (or `/var/log/mail.log`). A good delivery logs `relay=spamdam, ... status=sent`.
5. Switch the address to **Bounce with form**, send again, and check that the sender gets the reply with a link.
6. Send to an address that doesn't exist. Postfix should reject it with `550 5.1.1 ... Recipient address rejected`.

If something fails, see [Troubleshooting](NOTES.md#troubleshooting).
