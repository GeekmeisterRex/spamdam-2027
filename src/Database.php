<?php
declare(strict_types=1);

namespace SpamDam;

use PDO;

final class Database
{
    public static function connect(Config $config): PDO
    {
        $pdo = new PDO(
            (string) $config->get('db.dsn'),
            (string) $config->get('db.user'),
            (string) $config->get('db.password'),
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
