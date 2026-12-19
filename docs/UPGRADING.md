# Upgrading

- [From SpamDam 0.03 (2002)](#from-spamdam-003-2002)
- [Between SpamDam 2027 releases](#between-spamdam-2027-releases)

## From SpamDam 0.03 (2002)

0.03 used sendmail, an aliases file rebuilt through `sudo`, and PHP 4. This
version uses Postfix with MySQL lookups and PHP 8, so the upgrade is a side-by-side
install followed by a data import and a mail cutover. The old code is kept in
[`legacy/`](../legacy/) for reference only. **Don't run it**: it has remotely
exploitable security holes.

### What carries over

| 0.03 data | Becomes | Notes |
|---|---|---|
| `user` | `users` | Usernames, prefixes and domains are lowercased. |
| Passwords (unsalted MD5) | `legacy-md5-bcrypt:<bcrypt of the MD5>` | The old MD5 is wrapped in bcrypt at import, so the new database never holds crackable MD5 hashes. Users log in with their old password; it is re-hashed with PHP's `password_hash()` at that moment. Accounts with a blank or malformed old hash can't log in and must use "Forgot your password?". If you ran an earlier build that stored plain `legacy-md5:` hashes, `bin/spamdam maintenance` wraps them. |
| `rights.Admin` | `users.is_admin` | |
| `email` | `addresses` | `Active` `true`/`false`/`webform` become `active`/`disabled`/`webform`. Addresses are lowercased. |
| `email.Expires` (`m/d/Y` or `0`) | `expires_on` (date or empty) | `0` and unparseable values become "never". **Expiry was never enforced in 0.03 and now is**, so addresses with a past date start dropping mail. Review them before cutover (query below). |
| `stats` | `daily_stats` | Hit counts per address per day. |
| `counter.Emailnum` | `counters.address` | New addresses continue the old numbering. |

### What is skipped

`migrate-legacy` lists every skipped row at the end of its report, so you can fix them by hand:

- users with a missing or over-long (more than 64 characters) username, an invalid forwarding address, one on a SpamDam domain, or a username or email already taken (including by users you created before migrating);
- addresses that aren't valid, use a reserved name such as `admin@` or `postmaster@`, are on a domain not in `domains`, or already exist;
- addresses (and their stats) whose owner was skipped or no longer exists. These are only counted in the report (`N skipped, owner missing`), not listed one by one, so fix the owner and run the import again on an empty database if you need them.

Users whose domain isn't in `domains` are moved to the first configured domain.

### What doesn't carry over

- **Log files** in the old `logdir` (`log`, `<user>.log`). Archive them if you need them; new logs live in the database.
- **Flare links** already sent by 0.03. They stop working.
- **"Edit forwarding" links** in mail forwarded by 0.03 (`editemail.php?fid=…`). Address ids change, so these links can't be mapped.
- **The aliases file, smrsh link and sudoers entry.** They are no longer used.

### Steps

1. **Back up** the old database and mail config:
   ```sh
   mysqldump --single-transaction OLD_DB > spamdam-0.03.sql
   tar czf spamdam-0.03-etc.tgz /etc/mail /etc/spamdam /etc/aliases* /etc/sudoers* /etc/smrsh /usr/local/spamdam 2>/dev/null
   ```
   Find `OLD_DB` and the old log directory in the old `spamdam.config` (`dbname:` and `logdir:`). With 0.03's default layout it is `/usr/local/spamdam/spamdam-default/spamdam.config`.

2. **Install SpamDam 2027** following [INSTALL.md](INSTALL.md) steps 1 to 5, into a **new, empty** database (e.g. `spamdam`). Leave the old one untouched.
   - Put **every domain the old users had** in `domains` in the config (`SELECT DISTINCT Domain FROM user;` and the domains in `SELECT DispEmail FROM email;`), and later in Postfix's `relay_domains` and `transport`. Otherwise mail to existing addresses on a missing domain will be rejected.
   - Skip INSTALL step 6 (creating an admin). Admins are imported.
   - **Same server as 0.03?** Leave `postfix postfix-mysql` out of the package list in step 1. Installing Postfix removes sendmail, which would stop the old system before you're ready. You install Postfix at cutover (step 6 below).
   - **Same server, and 0.03 lives in `/usr/local/spamdam`?** That was 0.03's default, and it is also where this version installs, so INSTALL step 2 (`git clone`) fails. Move the old tree aside first and point the running 0.03 at its new place, so mail keeps flowing until cutover:
     ```sh
     ls -l /usr/local/spamdam              # spamdam-default should be a relative link (-> spamdam-<version>)
     mv /usr/local/spamdam /usr/local/spamdam-0.03
     # Repoint the absolute paths 0.03 set up (use your own paths if you changed them in configure.pl):
     ln -sfn /usr/local/spamdam-0.03/spamdam-default/scripts/spamdam-mail-filter.pl /etc/smrsh/smrsh-mailfilt
     ln -sfn /usr/local/spamdam-0.03/spamdam-default/web /var/www/html/spamdam     # /var/www/spamdam on Red Hat
     sed -i 's#/usr/local/spamdam/#/usr/local/spamdam-0.03/#g' /usr/local/spamdam-0.03/spamdam-default/spamdam.config
     visudo                                # change the spamdam-update-aliases.pl path the same way
     grep -rn '/usr/local/spamdam/' /etc/sudoers /etc/sudoers.d /usr/local/spamdam-0.03/spamdam-default/spamdam.config   # prints nothing
     ```
     Then send a test message to an existing 0.03 address and create one in the old web UI (that runs the `sudo` alias update) before you go on.

3. **Check for problems** in the old data before importing:
   ```sql
   -- Addresses that differ only by case (the import keeps the first and skips the rest)
   SELECT LOWER(DispEmail), COUNT(*) FROM email GROUP BY LOWER(DispEmail) HAVING COUNT(*) > 1;
   -- Duplicate usernames or emails, ignoring case
   SELECT LOWER(User), COUNT(*) FROM user GROUP BY LOWER(User) HAVING COUNT(*) > 1;
   SELECT LOWER(Email), COUNT(*) FROM user GROUP BY LOWER(Email) HAVING COUNT(*) > 1;
   -- Addresses whose expiry date is already past (they will start dropping mail)
   SELECT DispEmail, Expires FROM email WHERE Expires NOT IN ('0', '', '0000-00-00')
     AND STR_TO_DATE(Expires, '%m/%d/%Y') < CURDATE();
   -- Users whose forwarding address is on a disposable domain, and role addresses (both are skipped)
   SELECT User, Email FROM user WHERE SUBSTRING_INDEX(Email, '@', -1) IN (SELECT DISTINCT Domain FROM user);
   SELECT DispEmail FROM email WHERE SUBSTRING_INDEX(DispEmail, '@', 1)
     IN ('abuse','admin','administrator','hostmaster','info','mailer-daemon','noc','noreply','no-reply',
         'postmaster','root','security','spamdam','spamdam-bounces','ssl-admin','support','webmaster');
   ```
   The import skips problem rows and lists them, rather than failing. Fix what you want to keep in the old database (or a copy of it) first.

4. **Import:**
   ```sh
   sudo -u spamdam /usr/local/spamdam/bin/spamdam migrate-legacy \
       --legacy-dsn='mysql:host=localhost;dbname=OLD_DB' \
       --legacy-user=OLD_USER --legacy-password=OLD_PASSWORD
   ```
   It runs in one transaction: if anything fails nothing is written, and you can fix the data and run it again. The report ends with every row it skipped and why (see [What is skipped](#what-is-skipped)); re-create those by hand if you need them. Run it once, on an empty database: a second run imports nothing new, because every user and address is then "already taken".

5. **Finish the web side**: INSTALL.md steps 8 and 9 (Apache, cron). Log in with an imported admin account and check the address list. (On a new server, do step 7, Postfix, now too, and in step 6 just move the MX record.)

6. **Cut mail over** from sendmail to Postfix. Mail that arrives during the switch is retried by the sending servers, so a short gap loses nothing.
   ```sh
   systemctl disable --now sendmail
   # Remove what 0.03 added:
   #  - the spamdam aliases include / AliasFile line in /etc/mail/sendmail.mc
   #  - /etc/smrsh/smrsh-mailfilt
   #  - the spamdam-update-aliases.pl line in /etc/sudoers (or /etc/sudoers.d)
   #  - the /var/www/html/spamdam symlink
   #  - the old code in /usr/local/spamdam-0.03 (if you moved it in step 2), once you've
   #    verified the new system and no longer need its spamdam.config
   apt install postfix postfix-mysql     # replaces sendmail
   ```
   Then configure Postfix as in INSTALL step 7 (including the `recipient_delimiter` check) and `systemctl restart postfix`.

7. **Optional:** send old bookmarks to the new site by adding this to the old host's Apache config:
   ```apache
   RedirectMatch 301 ^/spamdam(/.*)?$ https://spamdam.example.com/
   ```

8. **Verify** with INSTALL step 10, then keep the old database dump for a while and drop the old database when you're happy.

## Between SpamDam 2027 releases

1. Read [CHANGELOG.md](../CHANGELOG.md) for anything marked **Upgrade note** or **Action needed**.
2. Back up the database (`mysqldump --single-transaction spamdam > spamdam-backup.sql`).
3. Update the code and dependencies:
   ```sh
   cd /usr/local/spamdam
   git pull
   composer install --no-dev --optimize-autoloader
   ```
4. Apply schema changes. `sql/schema.sql` only creates missing tables; it never alters existing ones. Releases that change the schema will ship numbered files in `sql/migrations/` (none exist yet). Apply any new ones in order with an admin MySQL account:
   ```sh
   for f in sql/migrations/*.sql; do mysql spamdam < "$f"; done   # only the ones you haven't applied
   ```
5. Compare `config/spamdam.example.php` with your `config/spamdam.php` for new settings. Missing settings fall back to the defaults in [CONFIGURATION.md](CONFIGURATION.md).
6. Reload PHP-FPM so OPcache picks up the new code: `systemctl reload php8.3-fpm`. The mail filter starts a new process per message, so it needs nothing.
