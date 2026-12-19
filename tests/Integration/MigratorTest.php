<?php
declare(strict_types=1);

namespace SpamDam\Tests\Integration;

use PDO;
use SpamDam\Legacy\Migrator;
use SpamDam\Repo\UserRepo;
use SpamDam\Web\Auth;

/** Uses an in-memory SQLite database as a stand-in for the SpamDam 0.03 tables. */
final class MigratorTest extends DbTestCase
{
    private function oldDb(): PDO
    {
        $old = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $old->exec('CREATE TABLE user (Id INT, User TEXT, Pass TEXT, Email TEXT, First TEXT, Last TEXT, Prefix TEXT, Domain TEXT)');
        $old->exec('CREATE TABLE rights (Userid INT, Admin TEXT)');
        $old->exec('CREATE TABLE email (Id INT, Userid INT, DispEmail TEXT, Active TEXT, Expires TEXT, Description TEXT, Logging TEXT, Created TEXT)');
        $old->exec('CREATE TABLE stats (DispId INT, Date TEXT, Counter INT)');
        $old->exec('CREATE TABLE counter (Id TEXT, Emailnum INT)');
        $md5 = md5('hunter2');
        $old->exec("INSERT INTO user VALUES
            (1, 'Jay', '$md5', 'jay@real.example', 'Jay', '', 'disp', 'dam.test'),
            (2, 'bad', '$md5', 'not an email', '', '', 'disp', 'dam.test'),
            (3, 'loop', '$md5', 'me@dam.test', '', '', 'disp', 'dam.test'),
            (4, 'twin', '$md5', 'JAY@real.example', '', '', 'disp', 'dam.test'),
            (5, 'far', '$md5', 'far@real.example', '', '', '9bad', 'gone.test')");
        $old->exec("INSERT INTO rights VALUES (1, 'true')");
        $old->exec("INSERT INTO email VALUES
            (1, 1, 'disp1@dam.test', 'true', '0', 'shop', 'stats', NULL),
            (2, 1, 'admin@dam.test', 'true', '0', '', 'stats', NULL),
            (3, 1, 'x@old-domain.example', 'true', '0', '', 'stats', NULL),
            (4, 1, 'DISP1@dam.test', 'true', '0', '', 'stats', NULL),
            (5, 1, 'disp2@dam.test', 'webform', '12/31/2030', '', 'weird', NULL),
            (6, 2, 'disp3@dam.test', 'true', '0', '', 'stats', NULL)");
        $old->exec("INSERT INTO counter VALUES ('1', 1500)");
        return $old;
    }

    public function testMigratesGoodRowsAndReportsBadOnes(): void
    {
        $report = implode("\n", (new Migrator($this->oldDb(), self::$pdo, ['dam.test', 'other.test']))->run());

        $users = self::$pdo->query('SELECT username, email, prefix, domain, is_admin, password_hash FROM users ORDER BY username')->fetchAll();
        $this->assertSame(['far', 'jay'], array_column($users, 'username'));
        $this->assertSame(['disp', 'dam.test'], [$users[0]['prefix'], $users[0]['domain']]);
        $this->assertSame(1, (int) $users[1]['is_admin']);
        $this->assertStringStartsWith(Auth::LEGACY_WRAPPED, $users[1]['password_hash']);
        $this->assertStringNotContainsString(md5('hunter2'), $users[1]['password_hash']);

        $addrs = self::$pdo->query('SELECT address, logging, expires_on FROM addresses ORDER BY address')->fetchAll();
        $this->assertSame(['disp1@dam.test', 'disp2@dam.test'], array_column($addrs, 'address'));
        $this->assertSame(['stats', '2030-12-31'], [$addrs[1]['logging'], $addrs[1]['expires_on']]);

        foreach (['invalid email', 'on a SpamDam domain', 'already used', 'admin@dam.test: reserved name',
                  "domain old-domain.example isn't configured", 'disp1@dam.test: already exists', '1 skipped, owner missing'] as $needle) {
            $this->assertStringContainsString($needle, $report);
        }

        $user = (new UserRepo(self::$pdo))->findByLogin('jay');
        $this->assertTrue((new Auth(self::$pdo, new UserRepo(self::$pdo)))->verify($user, 'hunter2'));
    }

    public function testMaintenanceWrapsRawLegacyHashes(): void
    {
        $uid = $this->makeUser('old');
        self::$pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute(['legacy-md5:' . md5('hunter2'), $uid]);
        $auth = new Auth(self::$pdo, new UserRepo(self::$pdo));
        $this->assertSame(1, $auth->wrapRawLegacyHashes());
        $this->assertSame(0, $auth->wrapRawLegacyHashes());
        $user = (new UserRepo(self::$pdo))->find($uid);
        $this->assertStringStartsWith(Auth::LEGACY_WRAPPED, $user['password_hash']);
        $this->assertTrue($auth->verify($user, 'hunter2'));
    }
}
