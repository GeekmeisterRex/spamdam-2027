<?php
declare(strict_types=1);

namespace SpamDam\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use SpamDam\Config;

abstract class DbTestCase extends TestCase
{
    protected static ?PDO $pdo = null;
    protected string $mailDir;

    protected function setUp(): void
    {
        if (self::$pdo === null) {
            try {
                self::$pdo = new PDO(getenv('SPAMDAM_TEST_DSN'), getenv('SPAMDAM_TEST_USER'), getenv('SPAMDAM_TEST_PASSWORD'), [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (\PDOException $e) {
                $this->markTestSkipped('No test database: ' . $e->getMessage());
            }
            self::$pdo->exec("SET time_zone = '+00:00'");
            self::$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach (self::$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
                self::$pdo->exec("DROP TABLE `$t`");
            }
            self::$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            self::$pdo->exec(file_get_contents(dirname(__DIR__, 2) . '/sql/schema.sql'));
        }
        self::$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['deliveries', 'daily_stats', 'flare_tokens', 'autoreplies', 'password_resets', 'email_changes', 'login_attempts', 'addresses', 'users'] as $t) {
            self::$pdo->exec("TRUNCATE TABLE $t");
        }
        self::$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        self::$pdo->exec("UPDATE counters SET value = 1000 WHERE name = 'address'");

        $this->mailDir = sys_get_temp_dir() . '/spamdam-mail-' . bin2hex(random_bytes(4));
        mkdir($this->mailDir);
        putenv('FAKE_SENDMAIL_DIR=' . $this->mailDir);
        putenv('FAKE_SENDMAIL_EXIT');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->mailDir . '/*') ?: []);
        @rmdir($this->mailDir);
    }

    /** @return array<string,mixed> */
    protected function configArray(): array
    {
        return [
            'db' => [
                'dsn' => getenv('SPAMDAM_TEST_DSN'),
                'user' => getenv('SPAMDAM_TEST_USER'),
                'password' => getenv('SPAMDAM_TEST_PASSWORD'),
            ],
            'base_url' => 'https://dam.test',
            'domains' => ['dam.test', 'other.test'],
            'mail' => [
                'sendmail_path' => dirname(__DIR__) . '/fixtures/fake-sendmail',
                'from_address' => 'spamdam@dam.test',
                'bounce_address' => 'bounces@dam.test',
                'flare_max_uses' => 2,
                'authserv_id' => 'mx.dam.test',
            ],
            'security' => ['cookie_secure' => false],
        ];
    }

    protected function config(): Config
    {
        return new Config($this->configArray());
    }

    protected function makeUser(string $name, bool $admin = false, string $password = 'correct horse battery'): int
    {
        $st = self::$pdo->prepare(
            'INSERT INTO users (username, email, password_hash, is_admin, prefix, domain) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$name, "$name@real.example", password_hash($password, PASSWORD_DEFAULT), $admin ? 1 : 0, 'disp', 'dam.test']);
        return (int) self::$pdo->lastInsertId();
    }

    protected function makeAddress(int $userId, string $address, string $state = 'active', string $logging = 'stats', ?string $expires = null): int
    {
        $st = self::$pdo->prepare(
            'INSERT INTO addresses (user_id, address, state, logging, expires_on, description) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$userId, $address, $state, $logging, $expires, 'shop']);
        return (int) self::$pdo->lastInsertId();
    }

    /** @return list<array{args: list<string>, body: string}> */
    protected function sentMail(): array
    {
        $out = [];
        $files = glob($this->mailDir . '/*.args') ?: [];
        sort($files);
        foreach ($files as $f) {
            $out[] = [
                'args' => explode("\n", rtrim((string) file_get_contents($f), "\n")),
                'body' => (string) file_get_contents(substr($f, 0, -5) . '.eml'),
            ];
        }
        return $out;
    }
}
