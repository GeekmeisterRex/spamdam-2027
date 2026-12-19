<?php
declare(strict_types=1);

namespace SpamDam\Web;

/** Thin wrapper over PHP sessions with hardened cookie settings and CSRF tokens. */
final class Session
{
    public function __construct(private bool $secure, private int $idleMinutes)
    {
    }

    /**
     * Starts the session with a hardened cookie and ends it after
     * $idleMinutes without a request.
     */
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
        // The __Host- prefix makes browsers accept the cookie only over HTTPS,
        // for this exact host and path "/", so a subdomain can't plant one.
        session_name($this->secure ? '__Host-spamdam' : 'spamdam');
        session_set_cookie_params([
            'lifetime' => 0,          // ends when the browser closes
            'path' => '/',
            'secure' => $this->secure,
            'httponly' => true,       // not readable from JavaScript
            'samesite' => 'Lax',      // not sent on cross-site POSTs
        ]);
        session_start();

        // Idle timeout: clear the old data and switch to a new session ID.
        $now = time();
        if (isset($_SESSION['last_seen']) && $now - $_SESSION['last_seen'] > $this->idleMinutes * 60) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['last_seen'] = $now;
    }

    /** The signed-in user's id, or null when nobody is logged in. */
    public function userId(): ?int
    {
        return isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : null;
    }

    /** Session version the user had at login; see users.session_version. */
    public function userVersion(): ?int
    {
        return isset($_SESSION['sv']) ? (int) $_SESSION['sv'] : null;
    }

    /**
     * Marks the session as logged in. A new session ID is issued first, so an
     * ID an attacker knew before login is useless afterwards (session fixation).
     */
    public function login(int $userId, int $sessionVersion = 0): void
    {
        session_regenerate_id(true);
        $_SESSION = ['uid' => $userId, 'sv' => $sessionVersion, 'last_seen' => time()];
    }

    /** Clears everything, including the CSRF token, and issues a new session ID. */
    public function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    /**
     * The per-session token every form posts back as "csrf". Another site can't
     * read it, so it can't forge a valid POST on the user's behalf.
     */
    public function csrfToken(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    /** Constant-time comparison of a posted token with the session's. */
    public function checkCsrf(?string $token): bool
    {
        return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
    }

    /**
     * One-time message for the next page. With an argument it stores the
     * message; without, it returns the stored message (or null) and clears it.
     */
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
