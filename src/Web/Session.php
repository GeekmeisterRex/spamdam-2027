<?php
declare(strict_types=1);

namespace SpamDam\Web;

/** Thin wrapper over PHP sessions with hardened cookie settings and CSRF tokens. */
final class Session
{
    public function __construct(private bool $secure, private int $idleMinutes)
    {
    }

    public function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        // Only use_strict_mode is set here. PHP 8.4+ deprecates changing
        // session.sid_length, session.sid_bits_per_character and
        // session.use_only_cookies; their defaults (128-bit IDs, cookies only)
        // are what we want anyway.
        ini_set('session.use_strict_mode', '1');
        session_name($this->secure ? '__Host-spamdam' : 'spamdam');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $this->secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        $now = time();
        if (isset($_SESSION['last_seen']) && $now - $_SESSION['last_seen'] > $this->idleMinutes * 60) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['last_seen'] = $now;
    }

    public function userId(): ?int
    {
        return isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : null;
    }

    /** Session version the user had at login; see users.session_version. */
    public function userVersion(): ?int
    {
        return isset($_SESSION['sv']) ? (int) $_SESSION['sv'] : null;
    }

    public function login(int $userId, int $sessionVersion = 0): void
    {
        session_regenerate_id(true);
        $_SESSION = ['uid' => $userId, 'sv' => $sessionVersion, 'last_seen' => time()];
    }

    public function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    public function csrfToken(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public function checkCsrf(?string $token): bool
    {
        return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
    }

    public function flash(?string $message = null): ?string
    {
        if ($message !== null) {
            $_SESSION['flash'] = $message;
            return null;
        }
        $m = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return $m;
    }
}
