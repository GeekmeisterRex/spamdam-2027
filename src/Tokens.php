<?php
declare(strict_types=1);

namespace SpamDam;

/** Random URL-safe tokens. Only hashes are stored in the database. */
final class Tokens
{
    public static function generate(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
