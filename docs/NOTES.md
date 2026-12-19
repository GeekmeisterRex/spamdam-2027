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
2. Postfix asks MySQL (`relay_recipient_maps`, read-only user) whether the address exists. If not, it rejects the message during SMTP with `550 5.1.1`, so SpamDam never accepts mail it would have to bounce.
3. `transport_maps` routes the domain to the `spamdam` pipe transport, which runs `bin/spamdam-filter <recipient> <sender>` as the `spamdam` user with the message on stdin, one recipient at a time.
4. The filter looks the address up, counts the hit, and then:
   - **active:** adds `X-SpamDam-Address`, the `[SD:…]` subject tag and the footer part, and re-sends it to the owner's real address through `/usr/sbin/sendmail`, with `mail.bounce_address` as envelope sender.
   - **webform:** if the sender qualifies, sends one "address closed" reply with a flare link. Otherwise the message is dropped.
   - **disabled, or past its expiry date:** drops the message.
5. It writes a log row at the address's logging level and exits with a code Postfix understands:

| Exit | Meaning | Postfix does |
|---|---|---|
| 0 | Handled (forwarded, replied or dropped) | Removes it from the queue |
| 67 | Address no longer exists (deleted between lookup and delivery) | Bounces it |
| 75 | Temporary problem (database down, sendmail failed, bad config) | Keeps it queued and retries |

### Who gets an "address closed" reply

Following RFC 3834, a reply goes to the **envelope sender** (never to `From:` or `Reply-To:`), is sent from the null sender `<>` with `Auto-Submitted: auto-replied`, and is skipped when:

- there is no envelope sender, or it's `MAILER-DAEMON`/`postmaster`;
- the message has `Auto-Submitted` (other than `no`), `Precedence: bulk/junk/list`, `List-Id`, `List-Unsubscribe` or `X-Spam-Flag: YES`;
- that sender already got a reply for that address within `mail.autoreply_interval_days`;
- the address already sent `mail.autoreply_daily_cap` replies today.

### The flare form

The link holds a 256-bit random token; only its SHA-256 is stored. It works
for `mail.flare_ttl_days` and for `mail.flare_max_uses` messages. The message
is sent **from SpamDam's own address** with the visitor's address in
`Reply-To`, and says plainly that the sender was not verified.

## Security model

- **No shell.** Sendmail is started with an argument array, and every address passed to it is validated first. No user input reaches a shell anywhere.
- **SQL:** PDO with real prepared statements (emulation off) for every query.
- **Passwords:** `password_hash()` with PHP's default algorithm (bcrypt today), at least 10 characters, re-hashed automatically when PHP's default gets stronger.
- **Sessions:** server-side PHP sessions; cookie `__Host-spamdam`, `Secure`, `HttpOnly`, `SameSite=Lax`, strict mode, new ID at login, idle timeout.
- **CSRF:** every POST, including login and the flare form, needs the session's token.
- **Brute force:** 5 failed logins per account (20 per IP) in 15 minutes locks further attempts for that window. Password-reset requests are throttled the same way. The flip side: anyone who knows a username can keep that account locked out by failing on purpose, and behind a proxy without `mod_remoteip` every visitor shares one IP, so 20 failures lock everyone out. Lower `login_max_attempts` or shorten the window to taste, and enable `mod_remoteip` behind a proxy.
- **Password changes end sessions:** a password reset, a password change on the account page, or an admin setting a password logs that user out everywhere else.
- **Forwarding address changes** made by users need a confirmation link sent to the new address, and can never point at a SpamDam domain (no mail loops). The pipe transport's `D` flag stops any loop that slips through.
- **Reserved names:** nobody can create `admin@`, `postmaster@`, `hostmaster@`, `webmaster@`, `abuse@` and similar role addresses, so a user can't receive certificate-authority domain-validation mail or mail meant for the operator.
- **Password reset:** the response never reveals whether an address has an account; links are single-use and expire after one hour.
- **Authorization:** every address, log and log-entry query includes the logged-in user's id; admin pages check `is_admin`. Admins can't delete themselves or remove their own admin rights.
- **Output:** all template output is HTML-escaped; Apache sends a CSP that forbids inline script and third-party content.
- **Least privilege:** the filter runs as `spamdam`, Postfix's lookup user can read one column, and the app's MySQL user can't change the schema. Only `public/` is served, and only `index.php` is passed to PHP.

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

- **Full messages** are stored only for addresses set to **Full messages** logging, and are removed after `retention.raw_message_days` by the nightly maintenance job. Without that cron job, nothing is ever removed.
- **Admins** can see the summary log (time, address, sender, subject) for all users at `/admin/log`, but not headers or bodies of other users' mail.
- Flare tokens, reset tokens and autoreply records store hashes, not the tokens or sender addresses themselves.
- Deleting a user deletes their addresses, stats and logs (foreign keys cascade).

## Backups

Back up the database and `config/spamdam.php`. Everything else is in git or
regenerated. For example, nightly:

```sh
mysqldump --single-transaction --routines spamdam | gzip > /var/backups/spamdam-$(date +%F).sql.gz
```

## Known limitations

- No two-factor authentication yet.
- No self-service sign-up; admins create users.
- One shared number sequence for generated addresses, and opening the **New address** page uses up a number even if you cancel (as 0.03 did).
- The UI is English only, and times are shown in UTC.
- Schema migrations are applied by hand (see [UPGRADING.md](UPGRADING.md#between-spamdam-2027-releases)).
- Only Apache and Postfix configs are provided.

## Troubleshooting

| Symptom | Check |
|---|---|
| Mail to a valid address is rejected with `550 5.1.1` | `postmap -q ADDRESS proxy:mysql:/etc/postfix/spamdam/recipients.cf` should print `OK`. If not: credentials in `recipients.cf`, or the column `GRANT`. Check `postconf relay_recipient_maps` too. |
| Mail is rejected with `Relay access denied` | The domain is missing from `relay_domains`. |
| Mail sits in the queue with `status=deferred (temporary failure)` | Run the filter by hand as the pipe user: `sudo -u spamdam /opt/spamdam/bin/spamdam-filter disp1000@spamdam.example.com test@example.org < some.eml; echo $?`. Exit 75 means a config or database problem; the error is printed. |
| `Permission denied` on `config/spamdam.php` | The `spamdam` user and the PHP-FPM user must both be in group `spamdam`, and the file mode is `640`. |
| Web UI shows "Your session expired" on every form | The site must be on HTTPS (the cookie is `Secure`). For local HTTP testing only, set `security.cookie_secure => false`. |
| Every page returns 404 except `/` | `mod_rewrite` isn't enabled, or `AllowOverride`/`<Directory>` doesn't match the install path. |
| PHP source is shown, or 503 | PHP-FPM isn't running, or the socket path in the vhost's `SetHandler` doesn't match `/run/php/`. |
| No "address closed" reply was sent | Look at the log entry's disposition: `discarded-automated`, `discarded-repeat`, `discarded-cap` or `discarded-nosender` say why. |
| Forwarded mail goes to junk | See [Forwarding, DKIM and DMARC](#forwarding-dkim-and-dmarc). |
