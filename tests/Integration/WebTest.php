<?php
declare(strict_types=1);

namespace SpamDam\Tests\Integration;

/** Drives the real web app through PHP's built-in server. */
final class WebTest extends DbTestCase
{
    private static $server = null;
    private static int $port = 0;
    private static string $cfg = '';
    private string $jar;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$server === null) {
            self::$cfg = sys_get_temp_dir() . '/spamdam-web-config.php';
            self::$port = random_int(20000, 40000);
            $root = dirname(__DIR__, 2);
            self::$server = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', "$root/public", "$root/tests/fixtures/router.php"],
                [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
                null,
                ['SPAMDAM_CONFIG' => self::$cfg, 'PATH' => getenv('PATH')]
            );
            register_shutdown_function(static fn () => proc_terminate(self::$server));
            for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', self::$port); $i++) {
                usleep(100000);
            }
        }
        // The built-in server can't see putenv(), so tell the fake sendmail where to write.
        file_put_contents(dirname(__DIR__) . '/fixtures/fake-sendmail.dir', $this->mailDir);
        file_put_contents(self::$cfg, '<?php return ' . var_export($this->configArray(), true) . ';');
        $this->jar = tempnam(sys_get_temp_dir(), 'jar');
    }

    protected function tearDown(): void
    {
        @unlink($this->jar);
        parent::tearDown();
    }

    /** @return array{status:int, body:string, location:?string} */
    private function req(string $method, string $path, array $post = [], bool $withCsrf = true, ?string $jar = null): array
    {
        $jar ??= $this->jar;
        if ($method === 'POST' && $withCsrf && !isset($post['csrf'])) {
            $post['csrf'] = $this->csrf($jar);
        }
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $headers = substr($raw, 0, $hsize);
        preg_match('/^Location:\s*(\S+)/mi', $headers, $m);
        return ['status' => $status, 'body' => substr($raw, $hsize), 'location' => $m[1] ?? null, 'headers' => $headers];
    }

    private function csrf(string $jar): string
    {
        $r = $this->req('GET', '/login', [], false, $jar);
        if ($r['status'] === 303) {
            $r = $this->req('GET', '/account', [], false, $jar);
        }
        preg_match('/name="csrf" value="([0-9a-f]+)"/', $r['body'], $m);
        return $m[1] ?? '';
    }

    private function login(string $user, string $pw = 'correct horse battery', ?string $jar = null): array
    {
        return $this->req('POST', '/login', ['login' => $user, 'password' => $pw], true, $jar);
    }

    public function testLoginRequiredAndWorks(): void
    {
        $this->makeUser('jay');
        $this->assertSame('/login', $this->req('GET', '/')['location']);
        $this->assertSame(401, $this->login('jay', 'wrong password')['status']);
        $r = $this->login('jay');
        $this->assertSame(303, $r['status']);
        $this->assertStringContainsString('HttpOnly', $r['headers']);
        $this->assertStringContainsString('SameSite=Lax', $r['headers']);
        $this->assertStringContainsString('My addresses', $this->req('GET', '/')['body']);
    }

    public function testPostWithoutCsrfTokenIsRejected(): void
    {
        $this->makeUser('jay');
        $this->assertSame(400, $this->req('POST', '/login', ['login' => 'jay', 'password' => 'correct horse battery'], false)['status']);
    }

    public function testLoginIsThrottled(): void
    {
        $this->makeUser('jay');
        for ($i = 0; $i < 5; $i++) {
            $this->login('jay', 'nope nope nope');
        }
        $r = $this->login('jay');
        $this->assertSame(401, $r['status']);
        $this->assertStringContainsString('Too many failed attempts', $r['body']);
    }

    public function testLegacyMd5PasswordIsUpgradedOnLogin(): void
    {
        $uid = $this->makeUser('old');
        self::$pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute(['legacy-md5:' . md5('hunter2'), $uid]);
        $this->assertSame(303, $this->login('old', 'hunter2')['status']);
        $hash = self::$pdo->query("SELECT password_hash FROM users WHERE id = $uid")->fetchColumn();
        $this->assertStringStartsWith('$2y$', $hash);
    }

    public function testCreateEditAndDeleteAddress(): void
    {
        $this->makeUser('jay');
        $this->login('jay');
        $form = $this->req('GET', '/addresses/new')['body'];
        $this->assertStringContainsString('value="disp1000"', $form);

        $r = $this->req('POST', '/addresses', ['local_part' => 'disp1000', 'domain' => 'dam.test', 'state' => 'active',
            'logging' => 'stats', 'expires_on' => '', 'description' => '<script>alert(1)</script>']);
        $this->assertSame(303, $r['status']);
        $list = $this->req('GET', '/')['body'];
        $this->assertStringContainsString('disp1000@dam.test', $list);
        $this->assertStringContainsString('&lt;script&gt;', $list);
        $this->assertStringNotContainsString('<script>alert', $list);

        $id = (int) self::$pdo->query("SELECT id FROM addresses WHERE address = 'disp1000@dam.test'")->fetchColumn();
        $r = $this->req('POST', "/addresses/$id", ['local_part' => 'disp1000', 'domain' => 'dam.test', 'state' => 'webform',
            'logging' => 'headers', 'expires_on' => '2030-01-31', 'description' => 'shop']);
        $this->assertSame(303, $r['status']);
        $row = self::$pdo->query("SELECT state, logging, expires_on FROM addresses WHERE id = $id")->fetch();
        $this->assertSame(['state' => 'webform', 'logging' => 'headers', 'expires_on' => '2030-01-31'], $row);

        $this->assertSame(303, $this->req('POST', "/addresses/$id/delete")['status']);
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM addresses')->fetchColumn());
    }

    public function testAddressValidation(): void
    {
        $this->makeUser('jay');
        $this->login('jay');
        $r = $this->req('POST', '/addresses', ['local_part' => "x' OR 1=1 --", 'domain' => 'gmail.com', 'state' => 'active', 'logging' => 'stats']);
        $this->assertSame(422, $r['status']);
        $this->assertStringContainsString('Pick one of the listed domains', $r['body']);
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM addresses')->fetchColumn());
    }

    public function testUsersCannotTouchEachOthersAddresses(): void
    {
        $a = $this->makeUser('alice');
        $this->makeUser('bob');
        $aliceAddr = $this->makeAddress($a, 'alice1@dam.test');
        $this->login('bob');

        $this->assertSame(404, $this->req('GET', "/addresses/$aliceAddr/edit")['status']);
        $this->assertSame(404, $this->req('POST', "/addresses/$aliceAddr", ['local_part' => 'stolen', 'domain' => 'dam.test', 'state' => 'active', 'logging' => 'stats'])['status']);
        $this->assertSame(404, $this->req('POST', "/addresses/$aliceAddr/delete")['status']);
        $this->assertSame(404, $this->req('GET', "/log?address=$aliceAddr")['status']);
        $this->assertSame('alice1@dam.test', self::$pdo->query("SELECT address FROM addresses WHERE id = $aliceAddr")->fetchColumn());
    }

    public function testOldCookieTrickDoesNotWork(): void
    {
        // SpamDam 0.03 trusted an "id" cookie. Make sure nothing like that exists now.
        $admin = $this->makeUser('root', true);
        $this->makeUser('bob');
        $this->login('bob');
        file_put_contents($this->jar, "127.0.0.1\tFALSE\t/\tFALSE\t0\tid\t$admin\n", FILE_APPEND);
        $this->assertSame(403, $this->req('GET', '/admin/users')['status']);
    }

    public function testAdminCanManageUsers(): void
    {
        $this->makeUser('root', true);
        $this->login('root');
        $r = $this->req('POST', '/admin/users', ['username' => 'carol', 'email' => 'carol@real.example', 'first_name' => 'C',
            'last_name' => 'D', 'prefix' => 'c', 'domain' => 'other.test', 'password' => 'long enough pw', 'password2' => 'long enough pw']);
        $this->assertSame(303, $r['status']);
        $this->assertStringContainsString('carol@real.example', $this->req('GET', '/admin/users')['body']);
        $carol = (int) self::$pdo->query("SELECT id FROM users WHERE username = 'carol'")->fetchColumn();
        $this->assertSame(303, $this->req('POST', "/admin/users/$carol/delete")['status']);
        $this->assertSame(0, (int) self::$pdo->query("SELECT COUNT(*) FROM users WHERE username = 'carol'")->fetchColumn());
    }

    public function testFlareFormFlow(): void
    {
        $uid = $this->makeUser('jay');
        $aid = $this->makeAddress($uid, 'closed@dam.test', 'webform');
        $token = (new \SpamDam\Repo\FlareRepo(self::$pdo))->issue($aid, 7);

        $this->assertSame(404, $this->req('GET', '/flare?t=bogus')['status']);
        $form = $this->req('GET', '/flare?t=' . $token);
        $this->assertSame(200, $form['status']);
        preg_match('/name="csrf" value="([0-9a-f]+)"/', $form['body'], $m);

        $r = $this->req('POST', '/flare', ['csrf' => $m[1], 'token' => $token, 'sender' => "friend@pal.example\nBcc: victim@x.com",
            'subject' => 'hi', 'message' => 'test']);
        $this->assertSame(422, $r['status']);

        $r = $this->req('POST', '/flare', ['csrf' => $m[1], 'token' => $token, 'sender' => 'friend@pal.example',
            'subject' => "Hello\r\nBcc: victim@x.com", 'message' => 'Call me']);
        $this->assertSame(200, $r['status']);
        $sent = $this->sentMail();
        $this->assertCount(1, $sent);
        $this->assertSame('jay@real.example', end($sent[0]['args']));
        $this->assertStringContainsString('Reply-To: friend@pal.example', $sent[0]['body']);
        [$head] = explode("\n\n", $sent[0]['body'], 2);
        $this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', $head);

        // flare_max_uses is 2 in the test config.
        $this->req('POST', '/flare', ['csrf' => $m[1], 'token' => $token, 'sender' => 'friend@pal.example', 'subject' => 's', 'message' => 'm']);
        $this->assertSame(404, $this->req('GET', '/flare?t=' . $token)['status']);
    }

    public function testPasswordResetFlow(): void
    {
        $uid = $this->makeUser('jay');
        $this->assertSame(303, $this->req('POST', '/forgot', ['email' => 'jay@real.example'])['status']);
        $this->assertSame(303, $this->req('POST', '/forgot', ['email' => 'nobody@real.example'])['status']);
        $sent = $this->sentMail();
        $this->assertCount(1, $sent);
        preg_match('#/reset\?t=([A-Za-z0-9_-]+)#', quoted_printable_decode($sent[0]['body']), $m);
        $form = $this->req('GET', '/reset?t=' . $m[1]);
        $this->assertSame(200, $form['status']);
        $r = $this->req('POST', '/reset', ['token' => $m[1], 'password' => 'brand new password', 'password2' => 'brand new password']);
        $this->assertSame(303, $r['status']);
        $this->assertSame(303, $this->login('jay', 'brand new password')['status']);
        // Links work once.
        $this->assertSame(400, $this->req('GET', '/reset?t=' . $m[1])['status']);
    }

    public function testReservedNamesCannotBeCreated(): void
    {
        $this->makeUser('root', true);
        $this->login('root');
        foreach (['admin', 'Postmaster', 'hostmaster+x', 'webmaster'] as $local) {
            $r = $this->req('POST', '/addresses', ['local_part' => $local, 'domain' => 'dam.test', 'state' => 'active', 'logging' => 'stats']);
            $this->assertSame(422, $r['status'], $local);
            $this->assertStringContainsString('reserved', $r['body']);
        }
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM addresses')->fetchColumn());
    }

    public function testUserWithRemovedDomainGetsNoDomains(): void
    {
        $uid = $this->makeUser('jay');
        self::$pdo->exec("UPDATE users SET domain = 'gone.test' WHERE id = $uid");
        $this->login('jay');
        $r = $this->req('POST', '/addresses', ['local_part' => 'x1', 'domain' => 'other.test', 'state' => 'active', 'logging' => 'stats']);
        $this->assertSame(422, $r['status']);
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM addresses')->fetchColumn());
    }

    public function testPasswordChangeEndsOtherSessions(): void
    {
        $this->makeUser('jay');
        $other = tempnam(sys_get_temp_dir(), 'jar');
        try {
            $this->login('jay');
            $this->login('jay', 'correct horse battery', $other);
            $this->assertSame(200, $this->req('GET', '/account', [], false, $other)['status']);

            $r = $this->req('POST', '/account', ['first_name' => '', 'last_name' => '', 'email' => 'jay@real.example',
                'new_password' => 'a whole new secret', 'new_password2' => 'a whole new secret', 'current_password' => 'correct horse battery']);
            $this->assertSame(303, $r['status']);
            // This session carries on, the other one is logged out.
            $this->assertSame(200, $this->req('GET', '/account')['status']);
            $this->assertSame('/login', $this->req('GET', '/account', [], false, $other)['location']);
        } finally {
            @unlink($other);
        }
    }

    public function testPasswordResetEndsSessions(): void
    {
        $this->makeUser('jay');
        $this->login('jay');
        $this->assertSame(200, $this->req('GET', '/account')['status']);

        $anon = tempnam(sys_get_temp_dir(), 'jar');
        try {
            $this->req('POST', '/forgot', ['email' => 'jay@real.example'], true, $anon);
            preg_match('#/reset\?t=([A-Za-z0-9_-]+)#', quoted_printable_decode($this->sentMail()[0]['body']), $m);
            $r = $this->req('POST', '/reset', ['token' => $m[1], 'password' => 'brand new password', 'password2' => 'brand new password'], true, $anon);
            $this->assertSame(303, $r['status']);
        } finally {
            @unlink($anon);
        }
        $this->assertSame('/login', $this->req('GET', '/account')['location']);
    }

    public function testForwardingAddressChangeNeedsConfirmation(): void
    {
        $uid = $this->makeUser('jay');
        $this->login('jay');
        $r = $this->req('POST', '/account', ['first_name' => 'J', 'last_name' => '', 'email' => 'jay@dam.test', 'current_password' => 'correct horse battery']);
        $this->assertSame(422, $r['status']);
        $this->assertStringContainsString('SpamDam domain', $r['body']);

        $r = $this->req('POST', '/account', ['first_name' => 'J', 'last_name' => '', 'email' => 'new@real.example', 'current_password' => 'correct horse battery']);
        $this->assertSame(303, $r['status']);
        $this->assertSame('jay@real.example', self::$pdo->query("SELECT email FROM users WHERE id = $uid")->fetchColumn());

        $sent = $this->sentMail();
        $this->assertCount(2, $sent);
        $this->assertSame('new@real.example', end($sent[0]['args']));
        // The current address is warned about the request.
        $this->assertSame('jay@real.example', end($sent[1]['args']));
        $this->assertStringContainsString('Subject: Change of your SpamDam forwarding address', $sent[1]['body']);
        $this->assertStringContainsString('new@real.example', quoted_printable_decode($sent[1]['body']));
        preg_match('#/account/confirm-email\?t=([A-Za-z0-9_-]+)#', quoted_printable_decode($sent[0]['body']), $m);

        // Opening the link alone changes nothing; the button does.
        $form = $this->req('GET', '/account/confirm-email?t=' . $m[1]);
        $this->assertSame(200, $form['status']);
        $this->assertSame('jay@real.example', self::$pdo->query("SELECT email FROM users WHERE id = $uid")->fetchColumn());
        $this->assertSame(200, $this->req('POST', '/account/confirm-email', ['token' => $m[1]])['status']);
        $this->assertSame('new@real.example', self::$pdo->query("SELECT email FROM users WHERE id = $uid")->fetchColumn());
        $this->assertSame(400, $this->req('GET', '/account/confirm-email?t=' . $m[1])['status']);
        // And the old address is told that it no longer gets the mail.
        $sent = $this->sentMail();
        $this->assertCount(3, $sent);
        $this->assertSame('jay@real.example', end($sent[2]['args']));
        $this->assertStringContainsString('Subject: Your SpamDam forwarding address changed', $sent[2]['body']);
    }

    public function testPasswordResetCancelsPendingAddressChange(): void
    {
        // Someone with the password asks to forward the mail to their own inbox...
        $uid = $this->makeUser('jay');
        $this->login('jay');
        $this->req('POST', '/account', ['first_name' => '', 'last_name' => '', 'email' => 'thief@evil.example', 'current_password' => 'correct horse battery']);
        preg_match('#/account/confirm-email\?t=([A-Za-z0-9_-]+)#', quoted_printable_decode($this->sentMail()[0]['body']), $change);

        // ...the owner resets the password...
        $anon = tempnam(sys_get_temp_dir(), 'jar');
        try {
            $this->req('POST', '/forgot', ['email' => 'jay@real.example'], true, $anon);
            $resetMail = array_values(array_filter($this->sentMail(), fn ($s) => str_contains($s['body'], 'Reset your SpamDam password')));
            preg_match('#/reset\?t=([A-Za-z0-9_-]+)#', quoted_printable_decode($resetMail[0]['body']), $m);
            $r = $this->req('POST', '/reset', ['token' => $m[1], 'password' => 'brand new password', 'password2' => 'brand new password'], true, $anon);
            $this->assertSame(303, $r['status']);

            // ...and the thief's confirmation link no longer works.
            $this->assertSame(400, $this->req('GET', '/account/confirm-email?t=' . $change[1], [], false, $anon)['status']);
            $this->assertSame(400, $this->req('POST', '/account/confirm-email', ['token' => $change[1]], true, $anon)['status']);
        } finally {
            @unlink($anon);
        }
        $this->assertSame('jay@real.example', self::$pdo->query("SELECT email FROM users WHERE id = $uid")->fetchColumn());
        $last = $this->sentMail();
        $last = end($last);
        $this->assertSame('jay@real.example', end($last['args']));
        $this->assertStringContainsString('Subject: Your SpamDam password was reset', $last['body']);
    }

    public function testPasswordChangeCancelsPendingAddressChangeAndNotifies(): void
    {
        $uid = $this->makeUser('jay');
        $this->login('jay');
        $this->req('POST', '/account', ['first_name' => '', 'last_name' => '', 'email' => 'other@real.example', 'current_password' => 'correct horse battery']);
        preg_match('#/account/confirm-email\?t=([A-Za-z0-9_-]+)#', quoted_printable_decode($this->sentMail()[0]['body']), $change);

        $r = $this->req('POST', '/account', ['first_name' => '', 'last_name' => '', 'email' => 'jay@real.example',
            'new_password' => 'a whole new secret', 'new_password2' => 'a whole new secret', 'current_password' => 'correct horse battery']);
        $this->assertSame(303, $r['status']);
        $this->assertSame(400, $this->req('GET', '/account/confirm-email?t=' . $change[1])['status']);
        $sent = $this->sentMail();
        $last = end($sent);
        $this->assertSame('jay@real.example', end($last['args']));
        $this->assertStringContainsString('Subject: Your SpamDam password was changed', $last['body']);
    }

    public function testPasswordAndAddressChangeTogetherKeepsTheNewRequest(): void
    {
        $uid = $this->makeUser('jay');
        $this->login('jay');
        $r = $this->req('POST', '/account', ['first_name' => '', 'last_name' => '', 'email' => 'new@real.example',
            'new_password' => 'a whole new secret', 'new_password2' => 'a whole new secret', 'current_password' => 'correct horse battery']);
        $this->assertSame(303, $r['status']);
        $confirm = array_values(array_filter($this->sentMail(), fn ($s) => end($s['args']) === 'new@real.example'));
        $this->assertCount(1, $confirm);
        preg_match('#/account/confirm-email\?t=([A-Za-z0-9_-]+)#', quoted_printable_decode($confirm[0]['body']), $m);
        $this->assertSame(200, $this->req('POST', '/account/confirm-email', ['token' => $m[1]])['status']);
        $this->assertSame('new@real.example', self::$pdo->query("SELECT email FROM users WHERE id = $uid")->fetchColumn());
    }

    public function testAdminPasswordChangeNotifiesUser(): void
    {
        $this->makeUser('root', true);
        $uid = $this->makeUser('jay');
        $this->login('root');
        $r = $this->req('POST', "/admin/users/$uid", ['username' => 'jay', 'email' => 'jay@real.example', 'first_name' => '',
            'last_name' => '', 'prefix' => 'disp', 'domain' => 'dam.test', 'password' => 'set by the admin', 'password2' => 'set by the admin']);
        $this->assertSame(303, $r['status']);
        $sent = $this->sentMail();
        $this->assertCount(1, $sent);
        $this->assertSame('jay@real.example', end($sent[0]['args']));
        $this->assertStringContainsString('An administrator (root)', quoted_printable_decode($sent[0]['body']));
    }

    public function testAdminForwardingChangeNotifiesOldAddress(): void
    {
        $this->makeUser('root', true);
        $uid = $this->makeUser('jay');
        $this->login('root');
        $r = $this->req('POST', "/admin/users/$uid", ['username' => 'jay', 'email' => 'jay-new@real.example', 'first_name' => '',
            'last_name' => '', 'prefix' => 'disp', 'domain' => 'dam.test']);
        $this->assertSame(303, $r['status']);
        $this->assertSame('jay-new@real.example', self::$pdo->query("SELECT email FROM users WHERE id = $uid")->fetchColumn());
        $sent = $this->sentMail();
        $this->assertCount(1, $sent);
        $this->assertSame('jay@real.example', end($sent[0]['args']));
        $body = quoted_printable_decode($sent[0]['body']);
        $this->assertStringContainsString('An administrator (root) changed your SpamDam forwarding address', $body);
        $this->assertStringContainsString('jay-new@real.example', $body);
    }

    public function testPhpVersionIsNotAnnounced(): void
    {
        $r = $this->req('GET', '/login');
        $this->assertSame(200, $r['status']);
        $this->assertStringNotContainsStringIgnoringCase('X-Powered-By', $r['headers']);
    }

    public function testAdminCannotSetForwardingToSpamDamDomain(): void
    {
        $this->makeUser('root', true);
        $this->login('root');
        $r = $this->req('POST', '/admin/users', ['username' => 'loop', 'email' => 'x1@other.test', 'first_name' => '',
            'last_name' => '', 'prefix' => 'l', 'domain' => 'dam.test', 'password' => 'long enough pw', 'password2' => 'long enough pw']);
        $this->assertSame(422, $r['status']);
        $this->assertSame(0, (int) self::$pdo->query("SELECT COUNT(*) FROM users WHERE username = 'loop'")->fetchColumn());
    }

    public function testWrappedLegacyMd5PasswordWorks(): void
    {
        $uid = $this->makeUser('old');
        self::$pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([\SpamDam\Web\Auth::wrapLegacyMd5(md5('hunter2')), $uid]);
        $this->assertSame(401, $this->login('old', 'wrong one')['status']);
        $this->assertSame(303, $this->login('old', 'hunter2')['status']);
        $this->assertStringStartsWith('$2y$', self::$pdo->query("SELECT password_hash FROM users WHERE id = $uid")->fetchColumn());
    }
}
