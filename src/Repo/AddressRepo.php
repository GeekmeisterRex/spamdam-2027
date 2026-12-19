<?php
declare(strict_types=1);

namespace SpamDam\Repo;

use PDO;

/** Disposable addresses (table `addresses`) and their daily hit counts. */
final class AddressRepo
{
    /**
     * What happens to mail for an address:
     * active   - forward to the owner's email address
     * disabled - accept and drop silently (expired addresses do the same)
     * webform  - bounce, with a link to the flare form (see FlareController)
     */
    public const STATES = ['active', 'disabled', 'webform'];
    /**
     * How much of each message is kept in the mail log:
     * none    - nothing, not even a log row
     * stats   - sender, subject and outcome
     * headers - also the full header block
     * spool   - also the whole message (trimmed after retention.raw_message_days)
     */
    public const LOGGING = ['none', 'stats', 'headers', 'spool'];

    public function __construct(private PDO $db)
    {
    }

    /**
     * Lookup used by the mail filter, joined with the owner's forwarding address.
     * @return array<string,mixed>|null
     */
    public function findForDelivery(string $address): ?array
    {
        $st = $this->db->prepare(
            'SELECT a.*, u.email AS owner_email, u.username AS owner_username
               FROM addresses a JOIN users u ON u.id = a.user_id
              WHERE a.address = ?'
        );
        $st->execute([strtolower($address)]);
        return $st->fetch() ?: null;
    }

    /**
     * Any address by id, whoever owns it. Web pages use findOwned() instead.
     * @return array<string,mixed>|null
     */
    public function find(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM addresses WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /**
     * Only returns the row when it belongs to $userId.
     * @return array<string,mixed>|null
     */
    public function findOwned(int $id, int $userId): ?array
    {
        $st = $this->db->prepare('SELECT * FROM addresses WHERE id = ? AND user_id = ?');
        $st->execute([$id, $userId]);
        return $st->fetch() ?: null;
    }

    /** True if any user already has this address. */
    public function exists(string $address): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM addresses WHERE address = ?');
        $st->execute([strtolower($address)]);
        return (bool) $st->fetchColumn();
    }

    /**
     * The user's addresses, most recently changed first, each with its total
     * hit count and the last day it got mail.
     * @return list<array<string,mixed>>
     */
    public function listForUser(int $userId): array
    {
        $st = $this->db->prepare(
            'SELECT a.*, COALESCE(SUM(s.hits), 0) AS hits, MAX(s.day) AS last_hit
               FROM addresses a LEFT JOIN daily_stats s ON s.address_id = a.id
              WHERE a.user_id = ?
              GROUP BY a.id
              ORDER BY a.updated_at DESC, a.id DESC'
        );
        $st->execute([$userId]);
        return $st->fetchAll();
    }

    /**
     * Atomically reserve the next number for generated addresses.
     * LAST_INSERT_ID(expr) stores the new value for this connection only, so
     * two requests at once still get different numbers. Returns the value
     * before the increment.
     */
    public function nextNumber(): int
    {
        $this->db->exec("UPDATE counters SET value = LAST_INSERT_ID(value + 1) WHERE name = 'address'");
        return (int) $this->db->query('SELECT LAST_INSERT_ID()')->fetchColumn() - 1;
    }

    /**
     * Inserts a validated address (see AddressController::validate()); an empty
     * expires_on means it never expires. Returns the new id.
     * @param array<string,mixed> $data
     */
    public function create(int $userId, array $data): int
    {
        $st = $this->db->prepare(
            'INSERT INTO addresses (user_id, address, state, expires_on, description, logging)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $userId, strtolower($data['address']), $data['state'], $data['expires_on'] ?: null,
            $data['description'] ?? '', $data['logging'],
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Updates an address; the user_id condition means nobody can edit another user's row.
     * @param array<string,mixed> $data
     */
    public function update(int $id, int $userId, array $data): void
    {
        $st = $this->db->prepare(
            'UPDATE addresses SET address = ?, state = ?, expires_on = ?, description = ?, logging = ?
              WHERE id = ? AND user_id = ?'
        );
        $st->execute([
            strtolower($data['address']), $data['state'], $data['expires_on'] ?: null,
            $data['description'] ?? '', $data['logging'], $id, $userId,
        ]);
    }

    /** Deletes the user's address and, through the foreign keys, its log and stats. */
    public function delete(int $id, int $userId): bool
    {
        $st = $this->db->prepare('DELETE FROM addresses WHERE id = ? AND user_id = ?');
        $st->execute([$id, $userId]);
        return $st->rowCount() > 0;
    }

    /** Adds one to the address's counter for $day (Y-m-d), creating the row if needed. */
    public function recordHit(int $addressId, string $day): void
    {
        $this->db->prepare(
            'INSERT INTO daily_stats (address_id, day, hits) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE hits = hits + 1'
        )->execute([$addressId, $day]);
    }
}
