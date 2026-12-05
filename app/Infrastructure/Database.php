<?php
declare(strict_types=1);

namespace App\Infrastructure;

use PDO;
use PDOException;

final class Database
{
    public static function connect(array $config): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $config['host'],
            (int) $config['port'],
            $config['name'],
            $config['charset']
        );

        try {
            $pdo = new PDO(
                $dsn,
                $config['username'],
                $config['password'],
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_STRINGIFY_FETCHES => false,
                ]
            );

            // The DSN already sets utf8mb4. Set the connection collation explicitly
            // without using the deprecated PDO::MYSQL_ATTR_INIT_COMMAND constant.
            $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');

            // Keep database timestamps in UTC.
            $pdo->exec("SET time_zone = '+00:00'");

            return $pdo;
        } catch (PDOException $exception) {
            throw new \RuntimeException(
                'Database connection failed.',
                0,
                $exception
            );
        }
    }
}
