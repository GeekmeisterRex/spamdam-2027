<?php
declare(strict_types=1);

namespace SpamDam;

/** Input checks shared by the web UI, the CLI and the mail filter. */
final class Validate
{
    /**
     * A plain addr-spec that is safe to hand to sendmail and to put in headers.
     * Returns the trimmed address, or null if it isn't acceptable.
     */
    public static function email(string $value): ?string
    {
        $value = trim($value);
        // Reject anything that could break out of a header or an argument list:
        // line breaks (header injection), angle brackets, commas and semicolons
        // (extra recipients), quotes and whitespace. 254 is the SMTP path limit.
        if ($value === '' || strlen($value) > 254 || preg_match('/[\r\n<>,;"\s]/', $value)) {
            return null;
        }
        // A leading "-" would be read as an option by sendmail.
        if (str_starts_with($value, '-')) {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : null;
    }

    /**
     * Local part we allow for disposable addresses: 1 to 64 characters of
     * a-z, 0-9 and . _ + = -, starting and ending with a letter or digit, with
     * no "..". Returns it lower-cased, or null.
     */
    public static function localPart(string $value): ?string
    {
        $value = strtolower(trim($value));
        return preg_match('/^[a-z0-9](?:[a-z0-9._+=-]{0,62}[a-z0-9])?$/', $value) && !str_contains($value, '..')
            ? $value : null;
    }

    /**
     * Role names that must never become a user's disposable address. Certificate
     * authorities send domain-validation mail to several of them (CA/B Forum BR
     * 3.2.2.4.4), and RFC 2142 / RFC 5321 expect the rest to reach the operator.
     */
    public const RESERVED_LOCAL_PARTS = [
        'abuse', 'admin', 'administrator', 'hostmaster', 'info', 'mailer-daemon', 'noc', 'noreply',
        'no-reply', 'postmaster', 'root', 'security', 'spamdam', 'spamdam-bounces', 'ssl-admin',
        'support', 'webmaster',
    ];

    /**
     * True if the local part, or its base before an extension, is reserved.
     * $delimiters is Postfix's recipient_delimiter (mail.recipient_delimiter):
     * every character in it starts an extension, as in Postfix. "+" is always
     * checked too. So "postmaster+x", or "postmaster-x" when "-" is a
     * delimiter, can't be claimed.
     */
    public static function isReservedLocalPart(string $local, string $delimiters = '+'): bool
    {
        $local = strtolower(trim($local));
        $base = substr($local, 0, strcspn($local, '+' . $delimiters));
        return in_array($local, self::RESERVED_LOCAL_PARTS, true) || in_array($base, self::RESERVED_LOCAL_PARTS, true);
    }

    /**
     * A user's forwarding address: a valid addr-spec that is not on a SpamDam
     * domain, so forwarded mail can't loop back in.
     * @param list<string> $spamdamDomains
     * @return string|null error message, or null when the address is fine
     */
    public static function forwardingProblem(string $value, array $spamdamDomains): ?string
    {
        $email = self::email($value);
        if ($email === null) {
            return 'Enter a valid forwarding email address.';
        }
        $domain = strtolower(substr($email, strrpos($email, '@') + 1));
        if (in_array($domain, array_map('strtolower', $spamdamDomains), true)) {
            return 'The forwarding address can\'t be on a SpamDam domain.';
        }
        return null;
    }

    /**
     * Text for a single header line, such as a subject: control characters
     * (including CR/LF) become spaces, then it is trimmed and cut to $max characters.
     */
    public static function headerText(string $value, int $max = 200): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
        return mb_substr(trim($value), 0, $max);
    }

    /**
     * A real calendar date in Y-m-d form (rejects 2026-02-30), or null.
     * The "!" resets unspecified fields so the time doesn't leak into the result.
     */
    public static function date(string $value): ?string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d && $d->format('Y-m-d') === $value ? $value : null;
    }
}
