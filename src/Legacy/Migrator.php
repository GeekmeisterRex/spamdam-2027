<?php
declare(strict_types=1);

namespace SpamDam\Legacy;

use PDO;
use SpamDam\Repo\AddressRepo;
use SpamDam\Validate;
use SpamDam\Web\Auth;

/**
 * Copies data from a SpamDam 0.03 database (tables user, rights, email, stats, counter)
 * into the new schema. Old MD5 passwords are stored wrapped in bcrypt
 * ("legacy-md5-bcrypt:...") and upgraded to password_hash() at each user's next login.
 * Rows that would break mail delivery (bad or looping emails, reserved names,
 * unconfigured domains, duplicates) are skipped and listed in the report.
 */
final class Migrator
{
    /**
     * @param list<string> $domains configured SpamDam domains; empty skips domain checks
     * @param string $delimiter mail.recipient_delimiter, for the reserved-name check
     */
    public function __construct(private PDO $old, private PDO $new, private array $domains = [], private string $delimiter = '+')
    {
        $this->domains = array_values(array_map('strtolower', $domains));
    }

    /**
     * Runs the whole copy in one transaction: on any error nothing is written.
     * Returns report lines: counts first, then every skipped or changed row.
     * @return list<string>
     */
    public function run(): array
    {
        $report = [];
        $problems = [];
        $this->new->beginTransaction();
        try {
            // 0.03 kept admin rights in a separate table: Userid => 'true'/'false'.
            $admins = [];
            foreach ($this->old->query('SELECT Userid, Admin FROM rights') as $r) {
                $admins[(int) $r['Userid']] = $r['Admin'] === 'true';
            }

            // Users created before the migration (e.g. with create-admin) win over old rows.
            $userMap = [];
            $seenNames = [];
            $seenEmails = [];
            foreach ($this->new->query('SELECT username, email FROM users') as $r) {
                $seenNames[strtolower((string) $r['username'])] = true;
                $seenEmails[strtolower((string) $r['email'])] = true;
            }
            $insUser = $this->new->prepare(
                'INSERT INTO users (username, email, first_name, last_name, password_hash, is_admin, prefix, domain)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($this->old->query('SELECT * FROM user ORDER BY Id') as $u) {
                $oldId = (int) $u['Id'];
                $name = strtolower(trim((string) $u['User']));
                $email = Validate::email((string) $u['Email']);
                $why = match (true) {
                    $name === '' || strlen($name) > 64 => 'missing or too long username',
                    isset($seenNames[$name]) => 'username already taken',
                    $email === null => 'invalid email "' . Validate::headerText((string) $u['Email'], 80) . '"',
                    isset($seenEmails[strtolower($email)]) => "email $email already used by another user",
                    Validate::forwardingProblem($email, $this->domains) !== null => "email $email is on a SpamDam domain",
                    default => null,
                };
                if ($why !== null) {
                    $problems[] = "Skipped user #$oldId ($name): $why";
                    continue;
                }
                $seenNames[$name] = true;
                $seenEmails[strtolower($email)] = true;

                // "!" can never match a password, so a user without a usable
                // old hash has to use "Forgot password" to get in.
                $hash = preg_match('/^[0-9a-f]{32}$/i', (string) $u['Pass']) ? Auth::wrapLegacyMd5((string) $u['Pass']) : '!';
                $prefix = strtolower((string) $u['Prefix']);
                if (!preg_match('/^[a-z][a-z0-9]{0,31}$/', $prefix)) {
                    $prefix = 'disp';
                }
                $domain = strtolower(trim((string) $u['Domain']));
                if ($this->domains && !in_array($domain, $this->domains, true)) {
                    $problems[] = "User $name: domain \"$domain\" isn't configured, set to {$this->domains[0]}";
                    $domain = $this->domains[0];
                }
                $insUser->execute([
                    $name, $email, Validate::headerText((string) $u['First'], 64), Validate::headerText((string) $u['Last'], 64),
                    $hash, !empty($admins[$oldId]) ? 1 : 0, $prefix, $domain,
                ]);
                $userMap[$oldId] = (int) $this->new->lastInsertId();
            }
            $report[] = 'Users: ' . count($userMap);

            // Old address id => new address id, for copying the stats below.
            $addrMap = [];
            $skipped = 0;
            $seenAddr = [];
            foreach ($this->new->query('SELECT address FROM addresses') as $r) {
                $seenAddr[strtolower((string) $r['address'])] = true;
            }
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
                $address = strtolower(trim((string) $a['DispEmail']));
                $at = strrpos($address, '@');
                $local = $at === false ? null : Validate::localPart(substr($address, 0, $at));
                $domain = $at === false ? '' : substr($address, $at + 1);
                $why = match (true) {
                    $local === null => 'not a valid address',
                    Validate::isReservedLocalPart($local, $this->delimiter) => 'reserved name',
                    $this->domains && !in_array($domain, $this->domains, true) => "domain $domain isn't configured",
                    isset($seenAddr[$address]) => 'already exists',
                    default => null,
                };
                if ($why !== null) {
                    $problems[] = 'Skipped address ' . Validate::headerText($address, 254) . ": $why";
                    continue;
                }
                $seenAddr[$address] = true;
                // 0.03 "Active" column: true = forward, false = off, webform = flare form.
                $state = ['true' => 'active', 'false' => 'disabled', 'webform' => 'webform'][$a['Active']] ?? 'active';
                $logging = in_array($a['Logging'], AddressRepo::LOGGING, true) ? $a['Logging'] : 'stats';
                $insAddr->execute([
                    $uid, $address, $state, self::legacyDate((string) $a['Expires']),
                    Validate::headerText((string) $a['Description'], 255), $logging, $a['Created'] ?: null,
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

            // Keep numbering new addresses after the old ones (never go backwards).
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
        return array_merge($report, $problems);
    }

    /**
     * Converts a 0.03 expiry date to Y-m-d, or null for "never". The old UI
     * stored "m/d/Y" or "0"; some rows have Y-m-d or "0000-00-00".
     */
    public static function legacyDate(string $v): ?string
    {
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', trim($v), $m) && checkdate((int) $m[1], (int) $m[2], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($v), $m) && $m[1] !== '0000') {
            return trim($v);
        }
        return null;
    }
}
