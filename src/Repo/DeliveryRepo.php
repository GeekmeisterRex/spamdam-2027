<?php
declare(strict_types=1);

namespace SpamDam\Repo;

use PDO;

/** The mail log (table `deliveries`): one row per message, if the address logs. */
final class DeliveryRepo
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * Logs one message. Text fields are cut to their column sizes; headers and
     * raw_message are null unless the address's logging level keeps them.
     * @param array<string,mixed> $row
     */
    public function record(array $row): void
    {
        $this->db->prepare(
            'INSERT INTO deliveries (address_id, disposition, envelope_sender, header_from, subject, headers, raw_message)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $row['address_id'], $row['disposition'], mb_substr($row['envelope_sender'] ?? '', 0, 254),
            mb_substr($row['header_from'] ?? '', 0, 998), mb_substr($row['subject'] ?? '', 0, 998),
            $row['headers'] ?? null, $row['raw_message'] ?? null,
        ]);
    }

    /**
     * The newest log rows for a user's addresses (or one address), without the
     * stored headers and message; has_headers/has_raw say whether they exist.
     * @return list<array<string,mixed>>
     */
    public function forUser(int $userId, ?int $addressId = null, int $limit = 200): array
    {
        $sql = 'SELECT d.id, d.address_id, d.received_at, d.disposition, d.envelope_sender, d.header_from,
                       d.subject, d.headers IS NOT NULL AS has_headers, d.raw_message IS NOT NULL AS has_raw,
                       a.address
                  FROM deliveries d JOIN addresses a ON a.id = d.address_id
                 WHERE a.user_id = ?';
        $args = [$userId];
        if ($addressId !== null) {
            $sql .= ' AND d.address_id = ?';
            $args[] = $addressId;
        }
        // LIMIT can't be a bound parameter here; the value is an int clamped to 1-1000.
        $sql .= ' ORDER BY d.received_at DESC, d.id DESC LIMIT ' . max(1, min($limit, 1000));
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    }

    /**
     * The newest log rows across all users, for the admin log page.
     * @return list<array<string,mixed>>
     */
    public function all(int $limit = 500): array
    {
        return $this->db->query(
            'SELECT d.id, d.received_at, d.disposition, d.envelope_sender, d.header_from, d.subject,
                    a.address, u.username
               FROM deliveries d JOIN addresses a ON a.id = d.address_id JOIN users u ON u.id = a.user_id
              ORDER BY d.received_at DESC, d.id DESC LIMIT ' . max(1, min($limit, 2000))
        )->fetchAll();
    }

    /**
     * One full log row, only if it is for one of $userId's addresses.
     * @return array<string,mixed>|null
     */
    public function findOwned(int $id, int $userId): ?array
    {
        $st = $this->db->prepare(
            'SELECT d.*, a.address FROM deliveries d JOIN addresses a ON a.id = d.address_id
              WHERE d.id = ? AND a.user_id = ?'
        );
        $st->execute([$id, $userId]);
        return $st->fetch() ?: null;
    }

    /**
     * Deletes log rows older than $logDays and drops stored messages older than
     * $rawDays (keeping the row). Returns the number of rows deleted.
     */
    public function purge(int $logDays, int $rawDays): int
    {
        $n = $this->db->prepare('DELETE FROM deliveries WHERE received_at < UTC_TIMESTAMP() - INTERVAL ? DAY');
        $n->execute([$logDays]);
        $this->db->prepare(
            'UPDATE deliveries SET raw_message = NULL
              WHERE raw_message IS NOT NULL AND received_at < UTC_TIMESTAMP() - INTERVAL ? DAY'
        )->execute([$rawDays]);
        return $n->rowCount();
    }
}
