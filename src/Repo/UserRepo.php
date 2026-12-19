<?php
declare(strict_types=1);

namespace SpamDam\Repo;

use PDO;

/** User accounts (table `users`). */
final class UserRepo
{
    public function __construct(private PDO $db)
    {
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /**
     * A user by email address or username, whichever was typed at login.
     * @return array<string,mixed>|null
     */
    public function findByLogin(string $login): ?array
    {
        $st = $this->db->prepare('SELECT * FROM users WHERE email = ? OR username = ? LIMIT 1');
        $st->execute([$login, $login]);
        return $st->fetch() ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findByEmail(string $email): ?array
    {
        $st = $this->db->prepare('SELECT * FROM users WHERE email = ?');
        $st->execute([$email]);
        return $st->fetch() ?: null;
    }

    /**
     * Every user with the number of addresses they have, for the admin list.
     * @return list<array<string,mixed>>
     */
    public function all(): array
    {
        return $this->db->query(
            'SELECT u.*, (SELECT COUNT(*) FROM addresses a WHERE a.user_id = u.id) AS address_count
               FROM users u ORDER BY u.username'
        )->fetchAll();
    }

    /**
     * Creates a user from validated data and hashes the password. Returns the new id.
     * @param array<string,mixed> $data
     */
    public function create(array $data, string $password): int
    {
        $st = $this->db->prepare(
            'INSERT INTO users (username, email, first_name, last_name, password_hash, is_admin, prefix, domain)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $data['username'], $data['email'], $data['first_name'] ?? '', $data['last_name'] ?? '',
            password_hash($password, PASSWORD_DEFAULT), !empty($data['is_admin']) ? 1 : 0,
            $data['prefix'] ?? 'disp', $data['domain'],
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Updates only the columns present in $data. Column names come from the
     * $allowed list, never from the input, so they are safe to put in the SQL.
     * @param array<string,mixed> $data
     */
    public function update(int $id, array $data): void
    {
        $allowed = ['username', 'email', 'first_name', 'last_name', 'prefix', 'domain', 'is_admin'];
        $sets = [];
        $args = [];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $data)) {
                $sets[] = "$col = ?";
                $args[] = $col === 'is_admin' ? ($data[$col] ? 1 : 0) : $data[$col];
            }
        }
        if (!$sets) {
            return;
        }
        $args[] = $id;
        $this->db->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);
    }

    /**
     * Sets a new password. Unless $endSessions is false (used for silent hash
     * upgrades at login), every existing session of the user stops working.
     */
    public function setPassword(int $id, string $password, bool $endSessions = true): void
    {
        $this->setPasswordHash($id, password_hash($password, PASSWORD_DEFAULT), $endSessions);
    }

    /**
     * Stores an already-built hash, e.g. a wrapped legacy MD5 hash.
     * With $endSessions, session_version + 1 makes App::user() log out every
     * existing session, and every open forwarding-address change and reset
     * link is cancelled: someone who had the old password could otherwise
     * still confirm a change of forwarding address to their own inbox.
     */
    public function setPasswordHash(int $id, string $hash, bool $endSessions = true): void
    {
        if (!$endSessions) {
            $this->db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $id]);
            return;
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')
                ->execute([$hash, $id]);
            $this->db->prepare('UPDATE email_changes SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL')
                ->execute([$id]);
            $this->db->prepare('UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL')
                ->execute([$id]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Deletes the user; their addresses, logs and links go with them (ON DELETE CASCADE). */
    public function delete(int $id): void
    {
        $this->db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }

    /** Number of administrator accounts. */
    public function countAdmins(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM users WHERE is_admin = 1')->fetchColumn();
    }
}
