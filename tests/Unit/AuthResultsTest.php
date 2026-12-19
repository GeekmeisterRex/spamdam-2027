<?php
declare(strict_types=1);

namespace SpamDam\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SpamDam\Mail\AuthResults;
use SpamDam\Mail\Message;

final class AuthResultsTest extends TestCase
{
    public function testParsesResultsAndDropsComments(): void
    {
        $p = AuthResults::parse('mx.example.net 1; (a comment; with "spf=pass") spf=pass (good (nested) one) smtp.mailfrom=a@b.example;'
            . ' dkim=pass header.d="b.example" header.s=sel; dmarc=none');
        $this->assertSame('mx.example.net', $p['authserv_id']);
        $this->assertSame(['method' => 'spf', 'result' => 'pass', 'props' => ['smtp.mailfrom' => 'a@b.example']], $p['results'][0]);
        $this->assertSame(['header.d' => 'b.example', 'header.s' => 'sel'], $p['results'][1]['props']);
        $this->assertSame('none', $p['results'][2]['result']);
        $this->assertNull(AuthResults::parse('   '));
    }

    public function testVerifiedSender(): void
    {
        $m = Message::parse("Authentication-Results: mx.example.net; spf=pass smtp.mailfrom=<Joe@B.Example.>\nSubject: x\n\nbody\n");
        $this->assertSame('spf', AuthResults::verifiedSender($m, ['mx.example.net'], 'joe@b.example'));
        $this->assertNull(AuthResults::verifiedSender($m, ['other.example.net'], 'joe@b.example'));
        $this->assertNull(AuthResults::verifiedSender($m, [''], 'joe@b.example'));
        $this->assertNull(AuthResults::verifiedSender($m, ['mx.example.net'], 'joe@c.example'));
        $this->assertNull(AuthResults::verifiedSender($m, ['mx.example.net'], 'no-at-sign'));

        $m = Message::parse("Authentication-Results: mx.example.net; dkim=pass header.i=@b.example\n\nbody\n");
        $this->assertSame('dkim', AuthResults::verifiedSender($m, ['mx.example.net'], 'joe@mail.b.example'));
        $this->assertNull(AuthResults::verifiedSender($m, ['mx.example.net'], 'joe@notb.example'));

        // A signature by a bare top-level domain never counts.
        $m = Message::parse("Authentication-Results: mx.example.net; dkim=pass header.d=example\n\nbody\n");
        $this->assertNull(AuthResults::verifiedSender($m, ['mx.example.net'], 'joe@b.example'));
    }
}
