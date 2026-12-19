<?php
declare(strict_types=1);

namespace SpamDam;

use PDO;

final class Database
{
    /**
     * @param string|null $account a config section such as 'db_filter' holding its
     *        own user and password; falls back to db.user when that section is absent
     */
    public static function connect(Config $config, ?string $account = null): PDO
    {
        $section = $account !== null && $config->get("$account.user") !== null ? $account : 'db';
        $pdo = new PDO(
            (string) $config->get('db.dsn'),
            (string) $config->get("$section.user"),
            (string) $config->get("$section.password"),
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }
}
