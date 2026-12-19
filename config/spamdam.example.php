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
    ],

    'security' => [
        // Failed logins allowed per account and per IP in the window below.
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
    ],
];
