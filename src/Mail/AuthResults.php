<?php
declare(strict_types=1);

namespace SpamDam\Mail;

/**
 * Reads the Authentication-Results headers (RFC 8601) that this server's own
 * mail checks (rspamd, or OpenDKIM + OpenDMARC) added, to tell whether an
 * envelope sender is real before SpamDam sends it an automatic reply.
 *
 * Only headers whose authserv-id is one of ours are trusted. A sender can put
 * any Authentication-Results header in a message, so Postfix must delete
 * incoming copies that use our authserv-id (see docs/INSTALL.md, step 7).
 */
final class AuthResults
{
    /**
     * How the envelope sender was verified: 'spf' or 'dkim', or null when it
     * wasn't. The result must be about the sender's own domain:
     * - spf=pass for smtp.mailfrom with exactly the sender's domain, or
     * - dkim=pass with header.d (or header.i) equal to the sender's domain
     *   or a parent of it (a signature by example.com covers mail.example.com).
     * @param list<string> $authservIds our authserv-ids (usually the mail server's host name)
     */
    public static function verifiedSender(Message $message, array $authservIds, string $sender): ?string
    {
        $at = strrpos($sender, '@');
        if ($at === false) {
            return null;
        }
        $senderDomain = self::domain(substr($sender, $at + 1));
        $ours = array_map(static fn ($id) => strtolower(trim((string) $id)), $authservIds);
        $ours = array_values(array_filter($ours, static fn ($id) => $id !== ''));
        if ($senderDomain === '' || $ours === []) {
            return null;
        }
        $dkim = false;
        foreach ($message->headers('Authentication-Results') as $value) {
            $parsed = self::parse($value);
            if ($parsed === null || !in_array($parsed['authserv_id'], $ours, true)) {
                continue;
            }
            foreach ($parsed['results'] as $r) {
                if ($r['result'] !== 'pass') {
                    continue;
                }
                if ($r['method'] === 'spf' && isset($r['props']['smtp.mailfrom'])) {
                    $from = $r['props']['smtp.mailfrom'];
                    $fromDomain = self::domain(str_contains($from, '@') ? substr($from, strrpos($from, '@') + 1) : $from);
                    if ($fromDomain === $senderDomain) {
                        return 'spf';
                    }
                }
                if ($r['method'] === 'dkim') {
                    $d = $r['props']['header.d'] ?? null;
                    if ($d === null && isset($r['props']['header.i'])) {
                        $i = $r['props']['header.i'];
                        $d = substr($i, (int) strrpos($i, '@') + (str_contains($i, '@') ? 1 : 0));
                    }
                    $d = $d === null ? '' : self::domain($d);
                    // A domain with no dot (a bare TLD) never counts.
                    if (str_contains($d, '.') && ($senderDomain === $d || str_ends_with($senderDomain, '.' . $d))) {
                        $dkim = true;
                    }
                }
            }
        }
        return $dkim ? 'dkim' : null;
    }

    /**
     * Splits one Authentication-Results value into its authserv-id and its
     * results, e.g. "mx.example.net; spf=pass smtp.mailfrom=a@b.example".
     * Comments in parentheses are dropped. Returns null if it can't be read.
     * @return array{authserv_id: string, results: list<array{method: string, result: string, props: array<string,string>}>}|null
     */
    public static function parse(string $value): ?array
    {
        // Drop (comments), which may contain ";" or "=". Repeat for nested ones.
        do {
            $value = (string) preg_replace('/\([^()]*\)/', ' ', $value, -1, $n);
        } while ($n > 0);
        $parts = array_map('trim', explode(';', $value));
        // The first part is "authserv-id [version]".
        $id = strtolower((string) (preg_split('/\s+/', $parts[0])[0] ?? ''));
        if ($id === '') {
            return null;
        }
        $results = [];
        foreach (array_slice($parts, 1) as $part) {
            if (!preg_match('/^([a-z0-9_-]+)\s*=\s*([a-z0-9_-]+)/i', $part, $m)) {
                continue; // "none", or something we don't understand
            }
            $props = [];
            if (preg_match_all('/\b([a-z0-9_-]+\.[a-z0-9_-]+)\s*=\s*("[^"]*"|[^\s;]+)/i', $part, $pm, PREG_SET_ORDER)) {
                foreach ($pm as $p) {
                    $props[strtolower($p[1])] ??= trim($p[2], '"');
                }
            }
            $results[] = ['method' => strtolower($m[1]), 'result' => strtolower($m[2]), 'props' => $props];
        }
        return ['authserv_id' => $id, 'results' => $results];
    }

    /** Lower-case domain without angle brackets or a trailing dot. */
    private static function domain(string $d): string
    {
        return strtolower(rtrim(trim($d, " \t<>"), '.'));
    }
}
