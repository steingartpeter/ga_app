<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use RuntimeException;
use SensitiveParameter;

final class Database
{
    private const string SQL_MODE = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,'
        . 'ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    /**
     * Új kapcsolat a config 'database' szakaszának egyik eleméből.
     *
     * @param array{host: string, port: int, socket: string, name: string, user: string, password: string} $settings
     */
    public static function connect(#[SensitiveParameter] array $settings): PDO
    {
        if ($settings['user'] === '' || $settings['name'] === '') {
            throw new RuntimeException(
                'Hiányzó adatbázis-beállítás: töltsd ki a config/local.php fájlt a config/local.example.php alapján.',
            );
        }

        $server = $settings['socket'] !== ''
            ? 'unix_socket=' . $settings['socket']
            : sprintf('host=%s;port=%d', $settings['host'], $settings['port']);

        $pdo = new PDO(
            sprintf('mysql:%s;dbname=%s;charset=utf8mb4', $server, $settings['name']),
            $settings['user'],
            $settings['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
                // Egy hívás egy utasítás: a migrációs futtató is erre épít.
                \Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
            ],
        );
        $pdo->exec("SET SESSION time_zone = '+00:00', sql_mode = '" . self::SQL_MODE . "'");

        return $pdo;
    }
}
