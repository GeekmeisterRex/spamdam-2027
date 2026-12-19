<?php
declare(strict_types=1);

namespace SpamDam;

use PDO;

/** Opens the PDO connection that the repositories share. */
final class Database
{
    /**
     * @param string|null $account a config section such as 'db_filter' holding its
     *        own user and password; falls back to db.user when that section is absent
     */
    public static function connect(Config $config, ?string $account = null): PDO
    {
        // The mail filter asks for 'db_filter', a MySQL account with fewer rights.
        // Installs that haven't set it up keep working with the main account.
        $section = $account !== null && $config->get("$account.user") !== null ? $account : 'db';
        $pdo = new PDO(
            (string) $config->get('db.dsn'),
            (string) $config->get("$section.user"),
            (string) $config->get("$section.password"),
            [
                // Every SQL error throws, so a failed write can't go unnoticed.
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                // Rows come back as ['column' => value] arrays.
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // Real server-side prepared statements: values never get spliced
                // into SQL text, and integers come back as ints.
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
        // Store and compare all DATETIME values in UTC, whatever the server's zone.
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }
}
