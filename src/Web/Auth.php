<?php
declare(strict_types=1);

namespace SpamDam\Web;

use PDO;
use SpamDam\Repo\UserRepo;

/** Password checks, legacy hash upgrade and login throttling. */
final class Auth
{
    public function __construct(
        private PDO $db,
        private UserRepo $users,
        private int $maxAttempts = 5,
        private int $windowMinutes = 15,
    ) {
    }

    public function isThrottled(string $login, string $ip): bool
    {
        $st = $this->db->prepare(
            'SELECT
               (SELECT COUNT(*) FROM login_attempts WHERE identifier = ? AND attempted_at > UTC_TIMESTAMP() - INTERVAL ? MINUTE),
               (SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > UTC_TIMESTAMP() - INTERVAL ? MINUTE)'
        );
        $st->execute([strtolower($login), $this->windowMinutes, $ip, $this->windowMinutes]);
        [$byLogin, $byIp] = $st->fetch(PDO::FETCH_NUM);
        return $byLogin >= $this->maxAttempts || $byIp >= $this->maxAttempts * 4;
    }

    /** @return array<string,mixed>|null the user on success */
    public function attempt(string $login, string $password, string $ip): ?array
    {
        $login = trim($login);
        if ($login === '' || $password === '' || $this->isThrottled($login, $ip)) {
            return null;
        }
        $user = $this->users->findByLogin($login);
        if ($user !== null && $this->verify($user, $password)) {
            $this->db->prepare('DELETE FROM login_attempts WHERE identifier = ?')->execute([strtolower($login)]);
            return $user;
        }
        if ($user === null) {
            // Spend about the same time as a real check so timing doesn't reveal accounts.
            password_verify($password, '$2y$10$Y9c7SoKwyvXoOGcIWxgEeeoRrFk.g5vJR3OxDcu9bNInwqNhKBnm6');
        }
        $this->db->prepare('INSERT INTO login_attempts (identifier, ip) VALUES (?, ?)')
            ->execute([strtolower($login), $ip]);
        return null;
    }

    /** @param array<string,mixed> $user */
    public function verify(array $user, string $password): bool
    {
        $hash = (string) $user['password_hash'];
        if (str_starts_with($hash, 'legacy-md5:')) {
            // Accounts imported from SpamDam 0.03 used unsalted MD5. Upgrade on first login.
            if (!hash_equals(substr($hash, 11), md5($password))) {
                return false;
            }
            $this->users->setPassword((int) $user['id'], $password);
            return true;
        }
        if (!password_verify($password, $hash)) {
            return false;
        }
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $this->users->setPassword((int) $user['id'], $password);
        }
        return true;
    }

    public function purge(): void
    {
        $this->db->exec('DELETE FROM login_attempts WHERE attempted_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
    }
}
