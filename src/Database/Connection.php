<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use EnrolmentSync\Config\AppConfig;
use PDO;

/**
 * Factory for PostgreSQL 16 PDO connections configured for UTC operation.
 */
final class Connection
{
    /**
     * Create a new PDO connection with strict error handling and UTC session timezone.
     */
    public static function create(AppConfig $config): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $config->dbHost,
            $config->dbPort,
            $config->dbName
        );

        $pdo = new PDO(
            $dsn,
            $config->dbUser,
            $config->dbPassword,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );

        $pdo->exec("SET TIME ZONE 'UTC'");

        return $pdo;
    }
}
