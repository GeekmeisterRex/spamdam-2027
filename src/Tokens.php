<?php
declare(strict_types=1);

namespace SpamDam;

/**
 * Random URL-safe tokens for links sent by email (password reset, flare form,
 * forwarding address confirmation). Only hashes are stored in the database, so
 * a leaked database dump can't be turned into working links.
 */
final class Tokens
{
    /**
     * base64url text without padding: 32 bytes (256 bits) gives 43 characters
     * that can go into a URL without escaping.
     */
    public static function generate(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /**
     * What the database stores and looks tokens up by. A plain SHA-256 is enough
     * here: unlike passwords, the tokens are long random values that can't be guessed.
     */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
