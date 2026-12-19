<?php
declare(strict_types=1);

namespace SpamDam;

final class Validate
{
    /** A plain addr-spec that is safe to hand to sendmail and to put in headers. */
    public static function email(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 254 || preg_match('/[\r\n<>,;"\s]/', $value)) {
            return null;
        }
        if (str_starts_with($value, '-')) {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : null;
    }

    /** Local part we allow for disposable addresses. */
    public static function localPart(string $value): ?string
    {
        $value = strtolower(trim($value));
        return preg_match('/^[a-z0-9](?:[a-z0-9._+=-]{0,62}[a-z0-9])?$/', $value) && !str_contains($value, '..')
            ? $value : null;
    }

    /** Single header line: no CR/LF, trimmed, bounded. */
    public static function headerText(string $value, int $max = 200): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
        return mb_substr(trim($value), 0, $max);
    }

    public static function date(string $value): ?string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d && $d->format('Y-m-d') === $value ? $value : null;
    }
}
