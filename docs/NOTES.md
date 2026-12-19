# Important notes

- [How mail flows](#how-mail-flows)
- [Security model](#security-model)
- [Forwarding, DKIM and DMARC](#forwarding-dkim-and-dmarc)
- [Privacy and logging](#privacy-and-logging)
- [Backups](#backups)
- [Known limitations](#known-limitations)
- [Troubleshooting](#troubleshooting)

## How mail flows

1. A message arrives for `disp1000@spamdam.example.com`. The domain is in `relay_domains`.
2. Postfix asks MySQL (`relay_recipient_maps`, read-only user) whether the address exists. If not, it rejects the message during SMTP with `550 5.1.1`, so SpamDam never accepts mail it would have to bounce. With a `recipient_delimiter` (e.g. `+`), Postfix also accepts `disp1000+shop@` when `disp1000@` exists.
3. `transport_maps` routes the domain to the `spamdam` pipe transport, which runs `bin/spamdam-filter <recipient> <sender>` as the `spamdam` user with the message on stdin, one recipient at a time. The `D` flag adds a `Delivered-To:` header and bounces a message that has already passed through the same address, which stops forwarding loops.
4. The filter looks the address up (an exact match first, then the part before `mail.recipient_delimiter`), and then:
   - **active:** removes any `X-SpamDam-*` headers the message arrived with, adds `X-SpamDam-Address` (and `X-SpamDam-Original-Sender` with the envelope sender, when there is one), the `[SD:…]` subject tag and the footer part, and re-sends it to the owner's real address through `/usr/sbin/sendmail`, with `mail.bounce_address` as envelope sender.
   - **webform:** if the sender qualifies, sends one "address closed" reply with a flare link. Otherwise the message is dropped.
   - **disabled, or past its expiry date:** drops the message.
5. It counts the hit, writes a log row at the address's logging level and exits with a code Postfix understands. Once a message has been forwarded or answered, a failure while counting or logging is written to the error log but never turns into a retry, so the owner can't get the same message twice.

| Exit | Meaning | Postfix does |
|---|---|---|
| 0 | Handled (forwarded, replied or dropped) | Removes it from the queue |
| 64 | Wrong arguments (the `master.cf` entry doesn't match `deploy/postfix/master.cf.snippet`) | Bounces it |
| 65 | Message is bigger than `mail.max_message_bytes` (`5.3.4`). Keep Postfix's `message_size_limit` lower so this never happens | Bounces it |
| 67 | Address no longer exists (deleted between lookup and delivery) | Bounces it |
| 75 | Temporary problem before the message was handled (database down, sendmail failed, bad config) | Keeps it queued and retries |

### Who gets an "address closed" reply

Following RFC 3834, a reply goes to the **envelope sender** (never to `From:` or `Reply-To:`), is sent from the null sender `<>` with `Auto-Submitted: auto-replied`, and is skipped when:

- there is no envelope sender, or it's `MAILER-DAEMON`/`postmaster`;
- the message has `Auto-Submitted` (other than `no`), `Precedence: bulk/junk/list`, `List-Id`, `List-Unsubscribe` or `X-Spam-Flag: YES`;
- the envelope sender isn't verified. Spam usually comes with a forged sender, and replying to it would send unwanted mail to an innocent person (backscatter) and get your server blocklisted. So SpamDam only replies when this server's own checks, in an `Authentication-Results` header with an authserv-id from `mail.authserv_id`, show `spf=pass` for exactly the sender's domain, or `dkim=pass` for the sender's domain or a parent domain of it. Headers with other authserv-ids are ignored, and Postfix deletes forged copies of ours on the way in (see [Installation, step 7](INSTALL.md#7-postfix)). With no checker set up, no replies are sent;
- that sender already got a reply for that address within `mail.autoreply_interval_days`;
- the address already sent `mail.autoreply_daily_cap` replies today.

### The flare form

The link holds a 256-bit random token; only its SHA-256 is stored. It works
for `mail.flare_ttl_days` and for `mail.flare_max_uses` messages, and only
while the address is still set to **Bounce with form** and hasn't expired. The message
is sent **from SpamDam's own address** with the visitor's address in
`Reply-To`, and says plainly that the sender was not verified.

## Security model

- **No shell.** Sendmail is started with an argument array, and every address passed to it is validated first. No user input reaches a shell anywhere.
- **SQL:** PDO with real prepared statements (emulation off) for every query.
- **Passwords:** `password_hash()` with PHP's default algorithm (bcrypt today), at least 10 characters, re-hashed automatically when PHP's default gets stronger.
- **Sessions:** server-side PHP sessions; cookie `__Host-spamdam`, `Secure`, `HttpOnly`, `SameSite=Lax`, strict mode, new ID at login, idle timeout.
- **CSRF:** every POST, including login and the flare form, needs the session's token.
- **Brute force:** 5 failed logins per account (20 per IP) in 15 minutes locks further attempts for that window. Password-reset requests are throttled the same way. The flip side: anyone who knows a username can keep that account locked out by failing on purpose, and behind a proxy without `mod_remoteip` every visitor shares one IP, so 20 failures lock everyone out. Lower `login_max_attempts` or shorten the window to taste, and enable `mod_remoteip` behind a proxy.
- **Password changes end sessions:** a password reset, a password change on the account page, or an admin setting a password logs that user out everywhere else, and cancels the user's open reset links and any pending forwarding-address change. So someone who knew the old password can't finish redirecting the mail after the owner resets it.
- **Forwarding address changes** made by users need a confirmation link sent to the new address, and can never point at a SpamDam domain (no mail loops). The pipe transport's `D` flag stops any loop that slips through.
- **Security notices:** the user's current address gets an email when their password is changed or reset (also by an admin), when a new forwarding address is requested, when it is confirmed, and when an admin changes it. Each notice says how to reset the password if the change wasn't theirs.
- **Forged headers:** `X-SpamDam-*` headers that arrive with a message are removed before forwarding, so the `X-SpamDam-Address` the owner sees, and can filter on, is always SpamDam's own.
- **Reserved names:** nobody can create `admin@`, `postmaster@`, `hostmaster@`, `webmaster@`, `abuse@` and similar role addresses, or extensions of them such as `postmaster+x@` (or `postmaster-x@` when `-` is in `mail.recipient_delimiter`), so a user can't receive certificate-authority domain-validation mail or mail meant for the operator.
- **Password reset:** the response never reveals whether an address has an account; links are single-use and expire after one hour. Login timing doesn't reveal accounts either: unknown users are checked against a dummy hash at the same bcrypt cost as real ones.
- **Old passwords:** MD5 hashes imported from 0.03 are stored wrapped in bcrypt and replaced by a normal hash at each user's next login.
- **Authorization:** every address, log and log-entry query includes the logged-in user's id; admin pages check `is_admin`. Admins can't delete themselves or remove their own admin rights.
- **Output:** all template output is HTML-escaped; Apache sends a CSP that forbids inline script and third-party content. Responses don't carry PHP's `X-Powered-By` version header.
- **Least privilege:** the filter runs as `spamdam` and can use its own MySQL account (`db_filter`) that can't read password hashes, Postfix's lookup user can read one column, and the app's MySQL user can't change the schema. Only `public/` is served, and only `index.php` is passed to PHP.

Report suspected vulnerabilities privately to the repository owner, not in a public issue.

## Forwarding, DKIM and DMARC

Forwarding mail you didn't originate is harder than it was in 2002:

- **SPF:** SpamDam re-sends with its own envelope sender (`mail.bounce_address`), so SPF is checked against **your** domain. Publish an SPF record for the disposable domain that includes this server.
- **DKIM:** the subject tag and the footer change the message, so the original sender's DKIM signature no longer verifies.
- **DMARC:** if the original sender's domain publishes `p=quarantine` or `p=reject`, and both SPF and DKIM now fail to align with their `From:` domain, big mailbox providers may junk or refuse the forwarded copy.

What to do:

- If forwarded mail from big senders goes missing or lands in junk, set `mail.tag_subject => false` and `mail.add_footer => false`. Messages are then passed on unchanged and DKIM usually survives. The `X-SpamDam-Address` header is still added for filtering.
- Better still, forward to a mailbox on a server that trusts this one, or have your inbox provider whitelist this server.
- Sign SpamDam's own mail (flare replies, reset links) with OpenDKIM for the disposable domain and publish a DMARC record.

## Privacy and logging

- **Full messages** are stored only for addresses set to **Full messages** logging, and are removed after `retention.raw_message_days` by the nightly maintenance job. Without that cron job, nothing is ever removed. Messages larger than `retention.raw_message_max_bytes` aren't stored; their log row says `-toobig`.
- **Admins** can see the summary log (time, address, sender, subject) for all users at `/admin/log`, but not headers or bodies of other users' mail.
- Flare tokens, reset tokens, email-confirmation tokens and autoreply records store hashes, not the tokens or sender addresses themselves.
- Deleting a user deletes their addresses, stats and logs (foreign keys cascade).

## Backups

Back up the database and `config/spamdam.php`. Everything else is in git or
regenerated. For example, nightly:

```sh
mysqldump --single-transaction --routines spamdam | gzip > /var/backups/spamdam-$(date +%F).sql.gz
```

## Known limitations

- No two-factor authentication yet.
- No self-service sign-up; admins create users. Forwarding addresses set by an admin aren't confirmed by email (the old address is still told about the change); ones users change themselves are.
- Role names such as `admin`, `postmaster`, `info` and `support` are reserved for everyone, admins included. The list is `Validate::RESERVED_LOCAL_PARTS` in `src/Validate.php`.
- One shared number sequence for generated addresses, and opening the **New address** page uses up a number even if you cancel (as 0.03 did).
- The UI is English only, and times are shown in UTC.
- Schema migrations are applied by hand (see [UPGRADING.md](UPGRADING.md#between-spamdam-2027-releases)).
- Only Apache and Postfix configs are provided.

## Troubleshooting

| Symptom | Check |
|---|---|
| Mail to a valid address is rejected with `550 5.1.1` | `postmap -q ADDRESS proxy:mysql:/etc/postfix/spamdam/recipients.cf` should print `OK`. If not: credentials in `recipients.cf`, or the column `GRANT`. Check `postconf relay_recipient_maps` too. |
| Mail is rejected with `Relay access denied` | The domain is missing from `relay_domains`. |
| Mail sits in the queue with `status=deferred (temporary failure)` | Run the filter by hand as the pipe user: `sudo -u spamdam /usr/local/spamdam/bin/spamdam-filter disp1000@spamdam.example.com test@example.org < some.eml; echo $?`. Exit 75 means a config or database problem; the error is printed. |
| `Permission denied` on `config/spamdam.php` | The `spamdam` user and the PHP-FPM user must both be in group `spamdam`, and the file mode is `640`. |
| Web UI shows "Your session expired" on every form | The site must be on HTTPS (the cookie is `Secure`). For local HTTP testing only, set `security.cookie_secure => false`. |
| Every page returns 404 except `/` | `mod_rewrite` isn't enabled, or `AllowOverride`/`<Directory>` doesn't match the install path. |
| PHP source is shown, or 503 | PHP-FPM isn't running, or the socket path in the vhost's `SetHandler` doesn't match `/run/php/`. |
| No "address closed" reply was sent | Look at the log entry's disposition: `discarded-automated`, `discarded-unverified`, `discarded-repeat`, `discarded-cap` or `discarded-nosender` say why. For `discarded-unverified`, check that `mail.authserv_id` matches the first word of the message's `Authentication-Results` header and that it shows `spf=pass` or `dkim=pass` for the sender's domain. |
| Forwarded mail goes to junk | See [Forwarding, DKIM and DMARC](#forwarding-dkim-and-dmarc). |
| Mail to `address+something@` bounces with `5.1.1 Unknown SpamDam address` | `mail.recipient_delimiter` doesn't match `postconf recipient_delimiter`. |
| Mail bounces with `5.3.4 Message too big for SpamDam` | Lower Postfix's `message_size_limit` below `mail.max_message_bytes`, or raise the latter. |
| Mail bounces with `mail forwarding loop` | A forwarding address leads back to a SpamDam address. Check the user's forwarding address and any forwarding rules at their real inbox. |
| A user changed their forwarding address but mail still goes to the old one | The change waits for the confirmation link sent to the new address (valid 24 hours). An admin can also set it directly. |
| A user was logged out unexpectedly | Their password was changed or reset (by them, or by an admin), which ends all their other sessions. |
| A user can't create addresses: "Your account's domain is no longer enabled" | Their domain was removed from `domains`. Edit the user and pick a configured domain. |
| `migrate-legacy` lists skipped rows | See [What is skipped](UPGRADING.md#what-is-skipped). Re-create anything you need by hand. |
