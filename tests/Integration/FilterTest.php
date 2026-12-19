<?php
declare(strict_types=1);

namespace SpamDam\Tests\Integration;

use SpamDam\Mail\Filter;
use SpamDam\Mail\Sendmail;
use SpamDam\Repo\AddressRepo;
use SpamDam\Repo\DeliveryRepo;
use SpamDam\Repo\FlareRepo;

final class FilterTest extends DbTestCase
{
    private function filter(): Filter
    {
        $c = $this->config();
        return new Filter($c, new AddressRepo(self::$pdo), new DeliveryRepo(self::$pdo), new FlareRepo(self::$pdo),
            new Sendmail((string) $c->get('mail.sendmail_path')));
    }

    private function msg(array $extra = []): string
    {
        $h = array_merge(['From' => 'Shop <news@shop.example>', 'To' => 'disp1000@dam.test', 'Subject' => 'Deals', 'Message-ID' => '<abc@shop.example>'], $extra);
        $out = '';
        foreach ($h as $k => $v) {
            $out .= "$k: $v\n";
        }
        return $out . "\nBuy now\n";
    }

    public function testForwardsActiveAddressToOwner(): void
    {
        $uid = $this->makeUser('jay');
        $aid = $this->makeAddress($uid, 'disp1000@dam.test');
        $f = $this->filter();

        $this->assertSame(0, $f->handle('Disp1000@dam.test', 'news@shop.example', $this->msg()));
        $this->assertSame('forwarded', $f->lastDisposition);

        $sent = $this->sentMail();
        $this->assertCount(1, $sent);
        $this->assertSame(['-i', '-f', 'bounces@dam.test', '--', 'jay@real.example'], $sent[0]['args']);
        $this->assertStringContainsString('Subject: [SD:disp1000@dam] Deals', $sent[0]['body']);
        $this->assertStringContainsString('X-SpamDam-Address: disp1000@dam.test', $sent[0]['body']);
        $this->assertStringContainsString("https://dam.test/addresses/$aid/edit", quoted_printable_decode($sent[0]['body']));
        $this->assertStringContainsString("Buy now\n", $sent[0]['body']);

        $f->handle('disp1000@dam.test', 'news@shop.example', $this->msg());
        $this->assertSame(2, (int) self::$pdo->query("SELECT hits FROM daily_stats WHERE address_id = $aid")->fetchColumn());
        $this->assertSame(2, (int) self::$pdo->query('SELECT COUNT(*) FROM deliveries')->fetchColumn());
    }

    public function testForgedSpamDamHeadersAreRemoved(): void
    {
        $uid = $this->makeUser('jay');
        $this->makeAddress($uid, 'disp1000@dam.test');
        $raw = $this->msg(['X-SpamDam-Address' => 'bank@dam.test', 'x-spamdam-original-sender' => "ceo@bank.example\n\tfolded"]);
        $this->assertSame(0, $this->filter()->handle('disp1000@dam.test', 'news@shop.example', $raw));
        $body = $this->sentMail()[0]['body'];
        $this->assertSame(1, substr_count(strtolower($body), 'x-spamdam-address:'));
        $this->assertStringContainsString('X-SpamDam-Address: disp1000@dam.test', $body);
        $this->assertStringNotContainsString('bank', $body);
        $this->assertStringNotContainsString('folded', $body);
        $this->assertStringContainsString('X-SpamDam-Original-Sender: news@shop.example', $body);
    }

    public function testUnknownAddressBounces(): void
    {
        $this->assertSame(Filter::EX_NOUSER, $this->filter()->handle('nobody@dam.test', 'x@y.z', $this->msg()));
        $this->assertSame([], $this->sentMail());
    }

    public function testSendmailFailureIsTemporary(): void
    {
        $this->makeAddress($this->makeUser('jay'), 'disp1000@dam.test');
        putenv('FAKE_SENDMAIL_EXIT=75');
        $this->assertSame(Filter::EX_TEMPFAIL, $this->filter()->handle('disp1000@dam.test', 'x@y.z', $this->msg()));
    }

    public function testDisabledAndExpiredAddressesDropMail(): void
    {
        $uid = $this->makeUser('jay');
        $this->makeAddress($uid, 'off@dam.test', 'disabled');
        $this->makeAddress($uid, 'old@dam.test', 'active', 'stats', '2020-01-01');
        $f = $this->filter();

        $this->assertSame(0, $f->handle('off@dam.test', 'x@y.z', $this->msg()));
        $this->assertSame('discarded', $f->lastDisposition);
        $this->assertSame(0, $f->handle('old@dam.test', 'x@y.z', $this->msg()));
        $this->assertSame('discarded-expired', $f->lastDisposition);
        $this->assertSame([], $this->sentMail());
    }

    public function testWebformRepliesOnceWithWorkingFlareLink(): void
    {
        $aid = $this->makeAddress($this->makeUser('jay'), 'closed@dam.test', 'webform');
        $f = $this->filter();

        $this->assertSame(0, $f->handle('closed@dam.test', 'friend@pal.example', $this->verified('pal.example') . $this->msg()));
        $this->assertSame('flare-offered', $f->lastDisposition);
        $sent = $this->sentMail();
        $this->assertCount(1, $sent);
        $this->assertSame(['-i', '-f', '<>', '--', 'friend@pal.example'], $sent[0]['args']);
        $this->assertStringContainsString('Auto-Submitted: auto-replied', $sent[0]['body']);
        $this->assertStringContainsString('In-Reply-To: <abc@shop.example>', $sent[0]['body']);
        $this->assertMatchesRegularExpression('#https://dam\.test/flare\?t=([A-Za-z0-9_-]{43})#', quoted_printable_decode($sent[0]['body']));

        preg_match('#flare\?t=([A-Za-z0-9_-]+)#', quoted_printable_decode($sent[0]['body']), $m);
        $row = (new FlareRepo(self::$pdo))->findUsable($m[1], 2);
        $this->assertNotNull($row);
        $this->assertSame($aid, (int) $row['address_id']);

        // Second message from the same sender: no second reply.
        $f->handle('closed@dam.test', 'Friend@pal.example', $this->verified('pal.example') . $this->msg());
        $this->assertSame('discarded-repeat', $f->lastDisposition);
        $this->assertCount(1, $this->sentMail());
    }

    public function testWebformNeverRepliesToAutomatedOrForgedSenders(): void
    {
        $this->makeAddress($this->makeUser('jay'), 'closed@dam.test', 'webform');
        $f = $this->filter();

        $f->handle('closed@dam.test', '', $this->msg());
        $this->assertSame('discarded-nosender', $f->lastDisposition);
        $f->handle('closed@dam.test', 'list@lists.example', $this->msg(['List-Id' => '<x.lists.example>']));
        $this->assertSame('discarded-automated', $f->lastDisposition);
        $f->handle('closed@dam.test', 'bot@x.example', $this->msg(['Auto-Submitted' => 'auto-generated']));
        $this->assertSame('discarded-automated', $f->lastDisposition);

        // The 2002 code passed this straight to a shell.
        $f->handle('closed@dam.test', "x'; touch /tmp/pwned; echo '@evil.example", $this->msg(['From' => "x'; touch /tmp/pwned; echo '"]));
        $this->assertSame('discarded-nosender', $f->lastDisposition);
        $this->assertSame([], $this->sentMail());
    }

    public function testLoggingLevels(): void
    {
        $uid = $this->makeUser('jay');
        $this->makeAddress($uid, 'none@dam.test', 'disabled', 'none');
        $this->makeAddress($uid, 'hdr@dam.test', 'disabled', 'headers');
        $this->makeAddress($uid, 'spool@dam.test', 'disabled', 'spool');
        $f = $this->filter();
        foreach (['none', 'hdr', 'spool'] as $a) {
            $f->handle("$a@dam.test", 'x@y.z', $this->msg());
        }
        $rows = self::$pdo->query('SELECT a.address, d.headers IS NOT NULL h, d.raw_message IS NOT NULL r, d.subject
            FROM deliveries d JOIN addresses a ON a.id = d.address_id ORDER BY a.address')->fetchAll();
        $this->assertCount(2, $rows);
        $this->assertSame(['hdr@dam.test', 1, 0, 'Deals'], [$rows[0]['address'], (int) $rows[0]['h'], (int) $rows[0]['r'], $rows[0]['subject']]);
        $this->assertSame(['spool@dam.test', 1, 1], [$rows[1]['address'], (int) $rows[1]['h'], (int) $rows[1]['r']]);
    }

    public function testFilterScriptExitCodes(): void
    {
        $this->makeAddress($this->makeUser('jay'), 'disp1000@dam.test');
        $cfg = $this->mailDir . '/config.php';
        file_put_contents($cfg, '<?php return ' . var_export($this->configArray(), true) . ';');
        $bin = dirname(__DIR__, 2) . '/bin/spamdam-filter';
        $run = function (string $rcpt) use ($bin, $cfg): int {
            $p = proc_open([$bin, $rcpt, 'x@y.z'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
                null, ['SPAMDAM_CONFIG' => $cfg, 'FAKE_SENDMAIL_DIR' => $this->mailDir, 'PATH' => getenv('PATH')]);
            fwrite($pipes[0], $this->msg());
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            return proc_close($p);
        };
        $this->assertSame(0, $run('disp1000@dam.test'));
        $this->assertSame(67, $run('nope@dam.test'));
        unlink($cfg);
        $this->assertSame(75, $run('disp1000@dam.test'));
    }

    public function testLoggingFailureAfterForwardDoesNotCauseRetry(): void
    {
        $this->makeAddress($this->makeUser('jay'), 'disp1000@dam.test');
        self::$pdo->exec('RENAME TABLE deliveries TO deliveries_off');
        try {
            $code = $this->filter()->handle('disp1000@dam.test', 'news@shop.example', $this->msg());
        } finally {
            self::$pdo->exec('RENAME TABLE deliveries_off TO deliveries');
        }
        $this->assertSame(Filter::EX_OK, $code);
        $this->assertCount(1, $this->sentMail());
    }

    public function testAddressExtensionReachesBaseAddress(): void
    {
        $uid = $this->makeUser('jay');
        $this->makeAddress($uid, 'disp1000@dam.test');
        $this->makeAddress($uid, 'shop+news@dam.test');
        $f = $this->filter();
        $this->assertSame(Filter::EX_OK, $f->handle('disp1000+deals@dam.test', 'news@shop.example', $this->msg()));
        $this->assertSame('forwarded', $f->lastDisposition);
        // An address that itself contains the delimiter still matches exactly.
        $this->assertSame(Filter::EX_OK, $f->handle('shop+news@dam.test', 'news@shop.example', $this->msg()));
        $this->assertSame(Filter::EX_NOUSER, $f->handle('nobody+x@dam.test', 'news@shop.example', $this->msg()));
        $this->assertCount(2, $this->sentMail());
    }

    public function testExtensionFallbackCanBeTurnedOff(): void
    {
        $this->makeAddress($this->makeUser('jay'), 'disp1000@dam.test');
        $cfg = $this->configArray();
        $cfg['mail']['recipient_delimiter'] = '';
        $c = new \SpamDam\Config($cfg);
        $f = new Filter($c, new AddressRepo(self::$pdo), new DeliveryRepo(self::$pdo), new FlareRepo(self::$pdo),
            new Sendmail((string) $c->get('mail.sendmail_path')));
        $this->assertSame(Filter::EX_NOUSER, $f->handle('disp1000+deals@dam.test', 'news@shop.example', $this->msg()));
    }

    public function testSpoolSkipsOversizedMessages(): void
    {
        $this->makeAddress($this->makeUser('jay'), 'spool@dam.test', 'disabled', 'spool');
        $cfg = $this->configArray();
        $cfg['retention'] = ['raw_message_max_bytes' => 50];
        $c = new \SpamDam\Config($cfg);
        $f = new Filter($c, new AddressRepo(self::$pdo), new DeliveryRepo(self::$pdo), new FlareRepo(self::$pdo),
            new Sendmail((string) $c->get('mail.sendmail_path')));
        $f->handle('spool@dam.test', 'x@y.z', $this->msg());
        $row = self::$pdo->query('SELECT disposition, raw_message IS NULL AS no_raw FROM deliveries')->fetch();
        $this->assertSame(['disposition' => 'discarded-toobig', 'no_raw' => 1], ['disposition' => $row['disposition'], 'no_raw' => (int) $row['no_raw']]);
    }

    public function testAutomatedHeaderWithSpaceBeforeColonIsRecognised(): void
    {
        $this->makeAddress($this->makeUser('jay'), 'closed@dam.test', 'webform');
        $raw = "From: bot@x.example\nAuto-Submitted : auto-replied\nSubject: Out of office\n\nAway\n";
        $f = $this->filter();
        $f->handle('closed@dam.test', 'bot@x.example', $raw);
        $this->assertSame('discarded-automated', $f->lastDisposition);
        $this->assertSame([], $this->sentMail());
    }

    /** An Authentication-Results line from this server (authserv-id mx.dam.test) with spf=pass for $domain. */
    private function verified(string $domain, string $id = 'mx.dam.test'): string
    {
        return "Authentication-Results: $id;\n\tspf=pass (sender SPF authorized) smtp.mailfrom=$domain\n";
    }

    public function testWebformOnlyRepliesToVerifiedSenders(): void
    {
        $this->makeAddress($this->makeUser('jay'), 'closed@dam.test', 'webform');
        $f = $this->filter();
        $unverified = [
            'no Authentication-Results' => $this->msg(),
            'someone else\'s authserv-id' => $this->verified('pal.example', 'mx.evil.example') . $this->msg(),
            'authserv-id only as a prefix' => $this->verified('pal.example', 'mx.dam.test.evil.example') . $this->msg(),
            'SPF pass for another domain' => $this->verified('evil.example') . $this->msg(),
            'SPF pass for a subdomain' => $this->verified('mail.pal.example') . $this->msg(),
            'SPF softfail' => "Authentication-Results: mx.dam.test; spf=softfail smtp.mailfrom=pal.example\n" . $this->msg(),
            'DKIM pass for another domain' => "Authentication-Results: mx.dam.test; dkim=pass header.d=evil.example\n" . $this->msg(),
            'DKIM pass for a lookalike' => "Authentication-Results: mx.dam.test; dkim=pass header.d=l.example\n" . $this->msg(),
            'DKIM fail' => "Authentication-Results: mx.dam.test; dkim=fail header.d=pal.example\n" . $this->msg(),
            'pass only in a comment' => "Authentication-Results: mx.dam.test; spf=none (spf=pass smtp.mailfrom=pal.example) smtp.mailfrom=pal.example\n" . $this->msg(),
            'DMARC pass alone' => "Authentication-Results: mx.dam.test; dmarc=pass header.from=pal.example\n" . $this->msg(),
        ];
        foreach ($unverified as $case => $raw) {
            $this->assertSame(0, $f->handle('closed@dam.test', 'friend@pal.example', $raw), $case);
            $this->assertSame('discarded-unverified', $f->lastDisposition, $case);
        }
        $this->assertSame([], $this->sentMail());
        $this->assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM flare_tokens')->fetchColumn());

        // DKIM for the sender's parent domain counts; several headers from our checkers are read.
        $raw = "Authentication-Results: mx.dam.test; spf=fail smtp.mailfrom=news.pal.example\n"
            . "Authentication-Results: MX.DAM.TEST 1;\n dkim=pass (2048-bit key) header.d=pal.example header.s=s1\n" . $this->msg();
        $f->handle('closed@dam.test', 'friend@news.pal.example', $raw);
        $this->assertSame('flare-offered', $f->lastDisposition);
        $this->assertCount(1, $this->sentMail());
    }

    public function testWebformSendsNoRepliesWithoutAuthservId(): void
    {
        $this->makeAddress($this->makeUser('jay'), 'closed@dam.test', 'webform');
        $cfg = $this->configArray();
        unset($cfg['mail']['authserv_id']);
        $c = new \SpamDam\Config($cfg);
        $f = new Filter($c, new AddressRepo(self::$pdo), new DeliveryRepo(self::$pdo), new FlareRepo(self::$pdo),
            new Sendmail((string) $c->get('mail.sendmail_path')));
        $f->handle('closed@dam.test', 'friend@pal.example', $this->verified('pal.example') . $this->msg());
        $this->assertSame('discarded-unverified', $f->lastDisposition);
        $this->assertSame([], $this->sentMail());
    }

    public function testFlareLinkStopsWorkingWhenAddressChanges(): void
    {
        $uid = $this->makeUser('jay');
        $aid = $this->makeAddress($uid, 'closed@dam.test', 'webform');
        $repo = new FlareRepo(self::$pdo);
        $token = $repo->issue($aid, 7);
        $this->assertNotNull($repo->findUsable($token, 3));
        self::$pdo->exec("UPDATE addresses SET state = 'disabled' WHERE id = $aid");
        $this->assertNull($repo->findUsable($token, 3));
        self::$pdo->exec("UPDATE addresses SET state = 'webform', expires_on = UTC_DATE() - INTERVAL 1 DAY WHERE id = $aid");
        $this->assertNull($repo->findUsable($token, 3));
    }

    public function testFilterScriptBouncesOversizedMessages(): void
    {
        $this->makeAddress($this->makeUser('jay'), 'disp1000@dam.test');
        $cfg = $this->configArray();
        $cfg['mail']['max_message_bytes'] = 100;
        $file = $this->mailDir . '/config.php';
        file_put_contents($file, '<?php return ' . var_export($cfg, true) . ';');
        $p = proc_open([dirname(__DIR__, 2) . '/bin/spamdam-filter', 'disp1000@dam.test', 'x@y.z'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
            null, ['SPAMDAM_CONFIG' => $file, 'FAKE_SENDMAIL_DIR' => $this->mailDir, 'PATH' => getenv('PATH')]);
        fwrite($pipes[0], $this->msg() . str_repeat("x\n", 200));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        $this->assertSame(65, proc_close($p));
        $this->assertStringContainsString('5.3.4', $out);
        $this->assertSame([], $this->sentMail());
    }
}
