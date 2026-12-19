<?php
declare(strict_types=1);

namespace SpamDam;

/**
 * Read-only access to config/spamdam.php, a PHP file that returns a nested
 * array (see config/spamdam.example.php for every key and its default).
 */
final class Config
{
    /** @param array<string,mixed> $values */
    public function __construct(private array $values)
    {
    }

    /**
     * Loads the config from $path, else from the SPAMDAM_CONFIG environment
     * variable (the tests use this), else from config/spamdam.php.
     */
    public static function load(?string $path = null): self
    {
        $path ??= getenv('SPAMDAM_CONFIG') ?: dirname(__DIR__) . '/config/spamdam.php';
        if (!is_file($path)) {
            throw new \RuntimeException("SpamDam config not found at $path");
        }
        $values = require $path;
        if (!is_array($values)) {
            throw new \RuntimeException("SpamDam config at $path must return an array");
        }
        return new self($values);
    }

    /**
     * Dotted lookup, e.g. get('mail.sendmail_path') reads $values['mail']['sendmail_path'].
     * Returns $default when any part of the path is missing.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $node = $this->values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }
        return $node;
    }

    /** The public URL of the web UI, without a trailing slash, for links in emails. */
    public function baseUrl(): string
    {
        return rtrim((string) $this->get('base_url', ''), '/');
    }

    /**
     * The domains SpamDam hands out addresses on, lower-cased.
     * @return list<string>
     */
    public function domains(): array
    {
        return array_values(array_map('strtolower', (array) $this->get('domains', [])));
    }
}
