<?php
declare(strict_types=1);

namespace SpamDam\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SpamDam\Legacy\Migrator;
use SpamDam\Mail\Composer;
use SpamDam\Validate;

final class ValidateTest extends TestCase
{
    public function testEmailRejectsHeaderAndShellTricks(): void
    {
        $this->assertSame('a.b+c@example.com', Validate::email(' a.b+c@example.com '));
        foreach ([
            "a@b.com\nBcc: x@y.com", "x'; rm -rf / #@evil.com", '-oQ/tmp@evil.com', 'Joe <joe@x.com>',
            'a@b.com, c@d.com', '', 'no-at-sign',
        ] as $bad) {
            $this->assertNull(Validate::email($bad), $bad);
        }
    }

    public function testLocalPart(): void
    {
        $this->assertSame('disp1000', Validate::localPart('Disp1000'));
        $this->assertSame('shop.amazon+x', Validate::localPart('shop.amazon+x'));
        foreach (['', '.a', 'a.', 'a..b', 'a b', 'a@b', str_repeat('a', 65), "a'b"] as $bad) {
            $this->assertNull(Validate::localPart($bad), $bad);
        }
    }

    public function testHeaderTextStripsNewlines(): void
    {
        $this->assertSame('Hi Bcc: x@y.com', Validate::headerText("Hi\r\nBcc: x@y.com"));
    }

    public function testComposerCannotBeHeaderInjected(): void
    {
        $msg = Composer::text('s@dam.test', 'SpamDam', 'o@x.com', "Subj\r\nBcc: victim@x.com", 'body', ['Reply-To' => "a@b.c\nBcc: v@x.com"]);
        [$head] = explode("\n\n", $msg, 2);
        $this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', $head);
    }

    public function testLegacyDates(): void
    {
        $this->assertSame('2003-02-01', Migrator::legacyDate('2/1/2003'));
        $this->assertNull(Migrator::legacyDate('0'));
        $this->assertNull(Migrator::legacyDate('0000-00-00'));
        $this->assertNull(Migrator::legacyDate('13/40/2003'));
    }

    public function testReservedLocalParts(): void
    {
        foreach (['admin', 'Postmaster', 'hostmaster+x', 'webmaster', 'abuse', 'spamdam-bounces'] as $l) {
            $this->assertTrue(Validate::isReservedLocalPart($l), $l);
        }
        foreach (['disp1000', 'admins', 'my.admin', 'shop+admin'] as $l) {
            $this->assertFalse(Validate::isReservedLocalPart($l), $l);
        }
        // Other recipient_delimiter characters, one or several, as Postfix allows.
        $this->assertFalse(Validate::isReservedLocalPart('postmaster-x'));
        $this->assertTrue(Validate::isReservedLocalPart('postmaster-x', '-'));
        $this->assertTrue(Validate::isReservedLocalPart('abuse_y', '-_'));
        $this->assertTrue(Validate::isReservedLocalPart('admin+z', '-'));
        $this->assertTrue(Validate::isReservedLocalPart('admin+z', ''));
        $this->assertFalse(Validate::isReservedLocalPart('my-admin', '-'));
    }

    public function testForwardingProblem(): void
    {
        $this->assertNull(Validate::forwardingProblem('me@real.example', ['dam.test']));
        $this->assertNotNull(Validate::forwardingProblem('me@DAM.test', ['dam.test']));
        $this->assertNotNull(Validate::forwardingProblem('not an address', ['dam.test']));
    }

    public function testDummyHashMatchesDefaultCost(): void
    {
        $default = password_get_info(password_hash('x', PASSWORD_DEFAULT))['options'];
        $this->assertSame($default, password_get_info(\SpamDam\Web\Auth::dummyHash())['options']);
    }
}
