<?php
declare(strict_types=1);

namespace SpamDam\Legacy;

use PDO;

/**
 * Copies data from a SpamDam 0.03 database (tables user, rights, email, stats, counter)
 * into the new schema. Old MD5 passwords are kept as "legacy-md5:<hash>" and upgraded
 * to password_hash() the first time each user logs in.
 */
final class Migrator
{
    public function __construct(private PDO $old, private PDO $new)
    {
    }

    /** @return list<string> */
    public function run(): array
    {
        $report = [];
        $this->new->beginTransaction();
        try {
            $admins = [];
            foreach ($this->old->query('SELECT Userid, Admin FROM rights') as $r) {
                $admins[(int) $r['Userid']] = $r['Admin'] === 'true';
            }

            $userMap = [];
            $insUser = $this->new->prepare(
                'INSERT INTO users (username, email, first_name, last_name, password_hash, is_admin, prefix, domain)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($this->old->query('SELECT * FROM user ORDER BY Id') as $u) {
                $hash = preg_match('/^[0-9a-f]{32}$/i', (string) $u['Pass']) ? 'legacy-md5:' . strtolower($u['Pass']) : '!';
                $insUser->execute([
                    strtolower((string) $u['User']), (string) $u['Email'], (string) $u['First'], (string) $u['Last'],
                    $hash, !empty($admins[(int) $u['Id']]) ? 1 : 0, strtolower((string) $u['Prefix']) ?: 'disp',
                    strtolower((string) $u['Domain']),
                ]);
                $userMap[(int) $u['Id']] = (int) $this->new->lastInsertId();
            }
            $report[] = 'Users: ' . count($userMap);

            $addrMap = [];
            $skipped = 0;
            $insAddr = $this->new->prepare(
                'INSERT INTO addresses (user_id, address, state, expires_on, description, logging, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, COALESCE(?, UTC_TIMESTAMP()))'
            );
            foreach ($this->old->query('SELECT * FROM email ORDER BY Id') as $a) {
                $uid = $userMap[(int) $a['Userid']] ?? null;
                if ($uid === null) {
                    $skipped++;
                    continue;
                }
                $state = ['true' => 'active', 'false' => 'disabled', 'webform' => 'webform'][$a['Active']] ?? 'active';
                $insAddr->execute([
                    $uid, strtolower((string) $a['DispEmail']), $state, self::legacyDate((string) $a['Expires']),
                    (string) $a['Description'], $a['Logging'] ?: 'stats', $a['Created'] ?: null,
                ]);
                $addrMap[(int) $a['Id']] = (int) $this->new->lastInsertId();
            }
            $report[] = 'Addresses: ' . count($addrMap) . ($skipped ? " ($skipped skipped, owner missing)" : '');

            $insStat = $this->new->prepare(
                'INSERT INTO daily_stats (address_id, day, hits) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE hits = hits + VALUES(hits)'
            );
            $n = 0;
            foreach ($this->old->query('SELECT DispId, Date, Counter FROM stats WHERE Date IS NOT NULL') as $s) {
                $aid = $addrMap[(int) $s['DispId']] ?? null;
                if ($aid !== null && (int) $s['Counter'] > 0) {
                    $insStat->execute([$aid, substr((string) $s['Date'], 0, 10), (int) $s['Counter']]);
                    $n++;
                }
            }
            $report[] = "Stats rows: $n";

            $counter = $this->old->query("SELECT Emailnum FROM counter WHERE Id = '1'")->fetchColumn();
            if ($counter !== false) {
                $this->new->prepare("UPDATE counters SET value = GREATEST(value, ?) WHERE name = 'address'")
                    ->execute([(int) $counter]);
                $report[] = "Address counter: $counter";
            }
            $this->new->commit();
        } catch (\Throwable $e) {
            $this->new->rollBack();
            throw $e;
        }
        $report[] = 'Done. Old passwords upgrade automatically at each user\'s next login.';
        return $report;
    }

    /** Old UI stored "m/d/Y" or "0" for never. */
    public static function legacyDate(string $v): ?string
    {
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', trim($v), $m) && checkdate((int) $m[1], (int) $m[2], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($v), $m) && $m[1] !== '0000') {
            return $v;
        }
        return null;
    }
}
