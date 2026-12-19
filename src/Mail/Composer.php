<?php
declare(strict_types=1);

namespace SpamDam\Mail;

use SpamDam\Validate;

/** Builds the small text-only messages SpamDam sends itself. */
final class Composer
{
    /**
     * A complete UTF-8 plain-text message (headers and quoted-printable body)
     * ready for Sendmail::send(). Every header value is cleaned of line breaks
     * first, so user input can't add headers.
     * @param array<string,string> $extraHeaders e.g. Reply-To, Auto-Submitted
     */
    public static function text(string $from, string $fromName, string $to, string $subject, string $body, array $extraHeaders = []): string
    {
        $headers = [
            'From' => self::mailbox($fromName, $from),
            'To' => $to,
            'Subject' => self::encode(Validate::headerText($subject, 250)),
            'Date' => date(DATE_RFC2822),
            'Message-ID' => '<' . bin2hex(random_bytes(12)) . '.' . self::domainOf($from) . '>',
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Transfer-Encoding' => 'quoted-printable',
        ];
        foreach ($extraHeaders as $k => $v) {
            $headers[$k] = Validate::headerText($v, 900);
        }
        $out = '';
        foreach ($headers as $k => $v) {
            $out .= "$k: $v\n";
        }
        // Quoted-printable needs CRLF line ends while encoding; the message is
        // then handed to sendmail with plain LF, which Postfix expects.
        $qp = str_replace("\r\n", "\n", quoted_printable_encode(str_replace("\n", "\r\n", $body)));
        return $out . "\n" . $qp . "\n";
    }

    /** RFC 2047-encodes header text only when it has characters outside printable ASCII. */
    public static function encode(string $text): string
    {
        return preg_match('/[^\x20-\x7E]/', $text) ? mb_encode_mimeheader($text, 'UTF-8', 'Q') : $text;
    }

    /** "Display Name <address>", with the name quoted or encoded as needed. */
    private static function mailbox(string $name, string $address): string
    {
        $name = Validate::headerText($name, 64);
        if ($name === '') {
            return $address;
        }
        $name = preg_match('/[^\x20-\x7E]/', $name) ? self::encode($name) : '"' . addcslashes($name, '"\\') . '"';
        return "$name <$address>";
    }

    /** Domain part of an address, used to make the Message-ID globally unique. */
    private static function domainOf(string $address): string
    {
        $at = strrpos($address, '@');
        return $at === false ? 'localhost' : substr($address, $at + 1);
    }
}
