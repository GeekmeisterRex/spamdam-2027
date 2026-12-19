<?php
declare(strict_types=1);

namespace SpamDam\Mail;

/**
 * Minimal RFC 5322 message wrapper. It never re-encodes the original body:
 * a footer is added by wrapping the original content in multipart/mixed,
 * which works the same for plain, HTML, multipart and base64 messages.
 */
final class Message
{
    /** @var list<string> raw header fields, each possibly folded over several lines */
    private array $headers;
    private string $body;

    private function __construct(array $headers, string $body)
    {
        $this->headers = $headers;
        $this->body = $body;
    }

    /** Splits a raw message into header fields and body. Line ends become LF. */
    public static function parse(string $raw): self
    {
        $raw = str_replace("\r\n", "\n", $raw);
        // Drop an mbox "From " separator line if Postfix passed one.
        if (str_starts_with($raw, 'From ')) {
            $nl = strpos($raw, "\n");
            $raw = $nl === false ? '' : substr($raw, $nl + 1);
        }
        // The first empty line ends the header block.
        $split = strpos($raw, "\n\n");
        if ($split === false) {
            $head = rtrim($raw, "\n");
            $body = '';
        } else {
            $head = substr($raw, 0, $split);
            $body = substr($raw, $split + 2);
        }
        // Split into fields at every line break that isn't followed by
        // whitespace; lines that start with whitespace continue the previous field.
        $headers = $head === '' ? [] : preg_split('/\n(?![ \t])/', $head);
        return new self(array_values(array_filter($headers, fn ($h) => $h !== '')), $body);
    }

    /** First value of a header, unfolded, or null. */
    public function header(string $name): ?string
    {
        foreach ($this->headers as $h) {
            $colon = strpos($h, ':');
            if ($colon !== false && strcasecmp(rtrim(substr($h, 0, $colon), " \t"), $name) === 0) {
                return trim(preg_replace('/\n[ \t]+/', ' ', substr($h, $colon + 1)));
            }
        }
        return null;
    }

    /**
     * Every value of a header, unfolded, top to bottom.
     * @return list<string>
     */
    public function headers(string $name): array
    {
        $out = [];
        foreach ($this->headers as $h) {
            $colon = strpos($h, ':');
            if ($colon !== false && strcasecmp(rtrim(substr($h, 0, $colon), " \t"), $name) === 0) {
                $out[] = trim(preg_replace('/\n[ \t]+/', ' ', substr($h, $colon + 1)));
            }
        }
        return $out;
    }

    /** All header fields as received, for the mail log. */
    public function headerBlock(): string
    {
        return implode("\n", $this->headers);
    }

    public function body(): string
    {
        return $this->body;
    }

    /** A copy with one more header field added at the end. The value must already be clean. */
    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[] = $name . ': ' . $value;
        return $clone;
    }

    /**
     * A copy without any header field whose name starts with $prefix
     * (case-insensitive), e.g. "X-SpamDam-" to drop copies a sender forged.
     */
    public function withoutHeadersStartingWith(string $prefix): self
    {
        $clone = clone $this;
        $clone->headers = array_values(array_filter(
            $this->headers,
            fn (string $h) => strncasecmp(ltrim($h), $prefix, strlen($prefix)) !== 0
        ));
        return $clone;
    }

    /**
     * A copy with $prefix put in front of the subject, unless it is already
     * there (e.g. on a reply), or a Subject header holding only the prefix.
     */
    public function withSubjectPrefix(string $prefix): self
    {
        $clone = clone $this;
        foreach ($clone->headers as $i => $h) {
            if (preg_match('/^Subject:[ \t]?(.*)$/si', $h, $m)) {
                if (!str_contains($m[1], $prefix)) {
                    $clone->headers[$i] = 'Subject: ' . $prefix . ' ' . $m[1];
                }
                return $clone;
            }
        }
        $clone->headers[] = 'Subject: ' . $prefix;
        return $clone;
    }

    /**
     * Append a text/plain part after the original content.
     * The original Content-* headers move into the first part, unchanged,
     * and the message itself becomes multipart/mixed.
     */
    public function withFooter(string $text): self
    {
        $contentHeaders = [];
        $other = [];
        foreach ($this->headers as $h) {
            if (preg_match('/^(Content-[A-Za-z-]+|MIME-Version):/i', $h)) {
                if (stripos($h, 'MIME-Version:') !== 0) {
                    $contentHeaders[] = $h;
                }
            } else {
                $other[] = $h;
            }
        }
        // No Content-Type means plain ASCII text (RFC 2045 default); say so explicitly.
        if (!$contentHeaders) {
            $contentHeaders[] = 'Content-Type: text/plain; charset=us-ascii';
        }

        // "=_" can never appear in quoted-printable or base64 content, so the
        // boundary can't clash with the original body.
        $boundary = '=_spamdam_' . bin2hex(random_bytes(12));
        $other[] = 'MIME-Version: 1.0';
        $other[] = "Content-Type: multipart/mixed;\n boundary=\"$boundary\"";

        $footer = quoted_printable_encode(str_replace("\n", "\r\n", $text));
        $footer = str_replace("\r\n", "\n", $footer);

        $body = "This is a multi-part message in MIME format.\n"
            . "--$boundary\n"
            . implode("\n", $contentHeaders) . "\n\n"
            . rtrim($this->body, "\n") . "\n"
            . "--$boundary\n"
            . "Content-Type: text/plain; charset=utf-8\n"
            . "Content-Transfer-Encoding: quoted-printable\n"
            . "Content-Disposition: inline\n\n"
            . $footer . "\n"
            . "--$boundary--\n";

        return new self($other, $body);
    }

    /** The full message, ready to pass to sendmail. */
    public function toString(): string
    {
        return implode("\n", $this->headers) . "\n\n" . $this->body;
    }

    /** Envelope-style address from a From/Reply-To value, e.g. "Joe <joe@x>" -> joe@x. */
    public static function extractAddress(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $value, $m)) {
            return $m[1];
        }
        if (preg_match('/([^\s<>",;:]+@[^\s<>",;:]+)/', $value, $m)) {
            return $m[1];
        }
        return null;
    }
}
