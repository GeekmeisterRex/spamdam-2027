<?php
// Copy to config/spamdam.php (or point SPAMDAM_CONFIG at another path) and edit.
// Keep this file readable only by the web server and the spamdam mail user:
//   chown root:spamdam config/spamdam.php && chmod 640 config/spamdam.php
return [
    'db' => [
        'dsn'      => 'mysql:host=localhost;dbname=spamdam;charset=utf8mb4',
        'user'     => 'spamdam',
        'password' => 'change-me',
    ],

    // Optional: a narrower MySQL account for the mail filter (see docs/INSTALL.md
    // step 4). Without this section the filter uses the 'db' account above.
    // 'db_filter' => [
    //     'user'     => 'spamdam_filter',
    //     'password' => 'change-me-too',
    // ],

    // Public base URL of the web UI, no trailing slash.
    'base_url' => 'https://spamdam.example.com',

    // Domains users may create disposable addresses under. Postfix must
    // relay these domains to the spamdam transport (see deploy/postfix).
    'domains' => ['spamdam.example.com'],

    'mail' => [
        // Path to Postfix's sendmail compatibility binary.
        'sendmail_path'  => '/usr/sbin/sendmail',
        // From: address for flare replies and system mail.
        'from_address'   => 'spamdam@spamdam.example.com',
        'from_name'      => 'SpamDam',
        // Envelope sender used when forwarding, so bounces come back here and
        // SPF checks pass at the destination.
        'bounce_address' => 'spamdam-bounces@spamdam.example.com',
        // Add a short "Sent to ... / edit" footer part to forwarded mail.
        'add_footer'     => true,
        // Prefix forwarded subjects with [SD:local@domain].
        'tag_subject'    => true,
        // How many times a flare link can be used, and for how long.
        'flare_max_uses' => 3,
        'flare_ttl_days' => 7,
        // At most this many "address closed" replies per address per day.
        'autoreply_daily_cap' => 50,
        // Only one "address closed" reply per sender per address in this many days.
        'autoreply_interval_days' => 7,
        // The authserv-id your SPF/DKIM checker (rspamd, or OpenDKIM + OpenDMARC)
        // writes in Authentication-Results headers, usually the mail server's
        // host name (a list is fine too). "Address closed" replies only go to
        // senders that SPF or DKIM verified there. Empty: no replies are sent.
        // See docs/INSTALL.md step 7.
        'authserv_id' => 'mx.example.com',
        // Must match Postfix's recipient_delimiter, so mail to disp1000+shop@
        // reaches disp1000@. Use '' if Postfix has no recipient_delimiter.
        'recipient_delimiter' => '+',
        // Bigger messages are bounced, never forwarded cut short. Keep Postfix's
        // message_size_limit below this.
        'max_message_bytes' => 30 * 1024 * 1024,
    ],

    'security' => [
        // Failed logins allowed per account in the window below (an IP gets four times this).
        'login_max_attempts'   => 5,
        'login_window_minutes' => 15,
        // Session idle timeout.
        'session_idle_minutes' => 60,
        // Behind a reverse proxy that terminates TLS? Keep true in production.
        'cookie_secure'        => true,
    ],

    'retention' => [
        // Delivery log rows older than this are deleted by `bin/spamdam maintenance`.
        'delivery_log_days' => 90,
        // Stored full messages ("spool" logging) are trimmed sooner.
        'raw_message_days'  => 14,
        // "spool" logging skips storing messages bigger than this (the log row stays).
        'raw_message_max_bytes' => 10 * 1024 * 1024,
    ],
];
