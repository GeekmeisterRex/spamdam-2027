<?php
declare(strict_types=1);

namespace SpamDam\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SpamDam\Mail\Message;

final class MessageTest extends TestCase
{
    private const PLAIN = "From: Joe <joe@example.com>\r\nTo: disp1000@dam.test\r\nSubject: Hello\r\n there\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nBody line\r\n";

    public function testParsesFoldedHeaders(): void
    {
        $m = Message::parse(self::PLAIN);
        $this->assertSame('Hello there', $m->header('subject'));
        $this->assertSame('Joe <joe@example.com>', $m->header('From'));
        $this->assertNull($m->header('X-Missing'));
        $this->assertSame("Body line\n", $m->body());
    }

    public function testSubjectPrefixIsAddedOnce(): void
    {
        $m = Message::parse(self::PLAIN)->withSubjectPrefix('[SD:disp1000@dam]');
        $this->assertStringStartsWith('[SD:disp1000@dam] Hello', $m->header('Subject'));
        $again = $m->withSubjectPrefix('[SD:disp1000@dam]');
        $this->assertSame(1, substr_count($again->toString(), '[SD:disp1000@dam]'));
    }

    public function testFooterWrapsOriginalContentUntouched(): void
    {
        $html = "From: a@b.c\nSubject: x\nMIME-Version: 1.0\nContent-Type: text/html; charset=utf-8\nContent-Transfer-Encoding: base64\n\n"
            . chunk_split(base64_encode('<html><body>hi</body></html>'), 76, "\n");
        $m = Message::parse($html)->withFooter("Sent to disp1@dam.test\n");
        $out = $m->toString();

        $this->assertMatchesRegularExpression('/^Content-Type: multipart\/mixed;\n boundary="(=_spamdam_[0-9a-f]+)"/m', $out);
        $this->assertSame(1, substr_count($out, 'MIME-Version: 1.0'));
        // The original part keeps its own headers and its encoded body byte for byte.
        $this->assertStringContainsString("Content-Type: text/html; charset=utf-8\nContent-Transfer-Encoding: base64\n\n"
            . rtrim(chunk_split(base64_encode('<html><body>hi</body></html>'), 76, "\n")), $out);
        $this->assertStringContainsString('Sent to disp1@dam.test', quoted_printable_decode($out));
        // The outer header block no longer claims base64.
        [$head] = explode("\n\n", $out, 2);
        $this->assertStringNotContainsString('base64', $head);
    }

    public function testFooterOnMessageWithoutContentType(): void
    {
        $out = Message::parse("Subject: x\n\nplain\n")->withFooter('foot')->toString();
        $this->assertStringContainsString("Content-Type: text/plain; charset=us-ascii\n\nplain\n", $out);
    }

    public function testStripsMboxFromLine(): void
    {
        $m = Message::parse("From joe@example.com Mon Jan  1 00:00:00 2027\nSubject: s\n\nb");
        $this->assertSame('s', $m->header('Subject'));
    }

    public function testExtractAddress(): void
    {
        $this->assertSame('joe@example.com', Message::extractAddress('"Joe, Q" <joe@example.com>'));
        $this->assertSame('joe@example.com', Message::extractAddress('joe@example.com (Joe)'));
        $this->assertNull(Message::extractAddress('nobody'));
    }

    public function testHeaderNameMayHaveSpaceBeforeColon(): void
    {
        $m = Message::parse("Auto-Submitted : auto-replied\nSubject:\tHi\n\nx");
        $this->assertSame('auto-replied', $m->header('Auto-Submitted'));
        $this->assertSame('Hi', $m->header('Subject'));
    }
}
