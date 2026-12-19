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
            password_verify($password, self::dummyHash());
        }
        $this->db->prepare('INSERT INTO login_attempts (identifier, ip) VALUES (?, ?)')
            ->execute([strtolower($login), $ip]);
        return null;
    }

    /** A bcrypt hash at the same cost password_hash(PASSWORD_DEFAULT) uses on this PHP. */
    public static function dummyHash(): string
    {
        // PHP 8.4 raised the default bcrypt cost from 10 to 12.
        return PHP_VERSION_ID >= 80400
            ? '$2y$12$n0P.kovOHQsnyz7B8Bm8susjvUp/QxT0blGF5yleHrnq426IdogL2'
            : '$2y$10$qhOK8En7asICtGaFS2vuwOmviNgUJ71rGz/BI2mtTmwgXS3tAN7T6';
    }

    /**
     * Wraps an unsalted MD5 hash from SpamDam 0.03 in bcrypt, so the database
     * never holds crackable MD5 hashes. Verified by verify() below.
     */
    public static function wrapLegacyMd5(string $md5Hex): string
    {
        return self::LEGACY_WRAPPED . password_hash(strtolower($md5Hex), PASSWORD_DEFAULT);
    }

    public const LEGACY_WRAPPED = 'legacy-md5-bcrypt:';
    private const LEGACY_RAW = 'legacy-md5:';

    /** @param array<string,mixed> $user */
    public function verify(array $user, string $password): bool
    {
        $hash = (string) $user['password_hash'];
        if (str_starts_with($hash, self::LEGACY_WRAPPED) || str_starts_with($hash, self::LEGACY_RAW)) {
            // Accounts imported from SpamDam 0.03 used unsalted MD5. Upgrade on first login.
            $ok = str_starts_with($hash, self::LEGACY_WRAPPED)
                ? password_verify(md5($password), substr($hash, strlen(self::LEGACY_WRAPPED)))
                : hash_equals(substr($hash, strlen(self::LEGACY_RAW)), md5($password));
            if (!$ok) {
                return false;
            }
            $this->users->setPassword((int) $user['id'], $password, false);
            return true;
        }
        if (!password_verify($password, $hash)) {
            return false;
        }
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $this->users->setPassword((int) $user['id'], $password, false);
        }
        return true;
    }

    /**
     * Wraps any raw "legacy-md5:" hashes left by an older migrate-legacy run.
     * @return int number of accounts converted
     */
    public function wrapRawLegacyHashes(): int
    {
        $n = 0;
        $rows = $this->db->query("SELECT id, password_hash FROM users WHERE password_hash LIKE 'legacy-md5:%'")->fetchAll();
        foreach ($rows as $r) {
            $md5 = substr((string) $r['password_hash'], strlen(self::LEGACY_RAW));
            if (preg_match('/^[0-9a-f]{32}$/i', $md5)) {
                $this->users->setPasswordHash((int) $r['id'], self::wrapLegacyMd5($md5), false);
                $n++;
            }
        }
        return $n;
    }

    public function purge(): void
    {
        $this->db->exec('DELETE FROM login_attempts WHERE attempted_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
    }
}
