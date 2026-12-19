<?php
declare(strict_types=1);

namespace SpamDam\Repo;

use PDO;
use SpamDam\Tokens;

/**
 * Flare form links (table `flare_tokens`) and the record of autoreplies sent,
 * which stops SpamDam from answering the same sender over and over.
 */
final class FlareRepo
{
    public function __construct(private PDO $db)
    {
    }

    /** Creates a token and returns it in clear text. Only its hash is stored. */
    public function issue(int $addressId, int $ttlDays): string
    {
        $token = Tokens::generate();
        $this->db->prepare(
            'INSERT INTO flare_tokens (address_id, token_hash, expires_at)
             VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ? DAY)'
        )->execute([$addressId, Tokens::hash($token), $ttlDays]);
        return $token;
    }

    /** @return array<string,mixed>|null token row joined with address and owner, if still usable */
    public function findUsable(string $token, int $maxUses): ?array
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }
        $st = $this->db->prepare(
            "SELECT f.id AS token_id, f.uses, a.id AS address_id, a.address, u.email AS owner_email
               FROM flare_tokens f
               JOIN addresses a ON a.id = f.address_id
               JOIN users u ON u.id = a.user_id
              WHERE f.token_hash = ? AND f.expires_at > UTC_TIMESTAMP() AND f.uses < ?
                AND a.state = 'webform' AND (a.expires_on IS NULL OR a.expires_on >= UTC_DATE())"
        );
        $st->execute([Tokens::hash($token), $maxUses]);
        return $st->fetch() ?: null;
    }

    /**
     * Uses up one of the token's uses. Returns false if the token was used up
     * by a concurrent request (the "uses < ?" check and increment are one statement).
     */
    public function consume(int $tokenId, int $maxUses): bool
    {
        $st = $this->db->prepare('UPDATE flare_tokens SET uses = uses + 1 WHERE id = ? AND uses < ?');
        $st->execute([$tokenId, $maxUses]);
        return $st->rowCount() === 1;
    }

    /** Links issued for this address since midnight UTC; the filter caps this per day. */
    public function issuedToday(int $addressId): int
    {
        $st = $this->db->prepare(
            'SELECT COUNT(*) FROM flare_tokens WHERE address_id = ? AND created_at >= UTC_DATE()'
        );
        $st->execute([$addressId]);
        return (int) $st->fetchColumn();
    }

    /** True if this sender may get an autoreply now; records it when so. */
    public function claimAutoreply(int $addressId, string $sender, int $intervalDays): bool
    {
        // Store a hash, not the sender's address: this table only needs to recognise repeats.
        $hash = hash('sha256', strtolower($sender));
        $st = $this->db->prepare(
            'INSERT INTO autoreplies (address_id, sender_hash, sent_at) VALUES (?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
               sent_at = IF(sent_at < UTC_TIMESTAMP() - INTERVAL ? DAY, UTC_TIMESTAMP(), sent_at)'
        );
        $st->execute([$addressId, $hash, $intervalDays]);
        // MySQL reports 1 for insert, 2 for an update that changed the row, 0 for no change.
        return $st->rowCount() > 0;
    }

    /** Deletes old tokens and autoreply records. Run by `bin/spamdam maintenance`. */
    public function purge(): void
    {
        $this->db->exec('DELETE FROM flare_tokens WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
        $this->db->exec('DELETE FROM autoreplies WHERE sent_at < UTC_TIMESTAMP() - INTERVAL 60 DAY');
    }
}
