<?php

declare(strict_types=1);

/*
 * Verziózott alapbeállítások. A jelszavak és a gépenként eltérő értékek a config/local.php
 * fájlba kerülnek (minta: local.example.php). Más helyi beállításfájl, például tesztadatbázishoz,
 * a GA_APP_LOCAL_CONFIG környezeti változóval adható meg.
 */
$config = [
    'display_timezone' => 'Europe/Budapest',
    'database' => [
        // A webalkalmazás és a cron-folyamatok kapcsolata, táblaszintű jogokkal.
        'app' => [
            'host' => 'localhost',
            'port' => 3306,
            'socket' => '',
            'name' => 'ga_app',
            'user' => '',
            'password' => '',
        ],
        // Kizárólag a bin/migrate.php kapcsolata.
        'migration' => [
            'host' => 'localhost',
            'port' => 3306,
            'socket' => '',
            'name' => 'ga_app',
            'user' => '',
            'password' => '',
        ],
    ],
];

$override = getenv('GA_APP_LOCAL_CONFIG');
$localFile = is_string($override) && $override !== '' ? $override : __DIR__ . '/local.php';

if (is_file($localFile)) {
    $config = array_replace_recursive($config, require $localFile);
} elseif ($localFile === $override) {
    // Megadott, de hiányzó fájlnál nem térhetünk vissza csendben másik adatbázisra.
    throw new RuntimeException('A GA_APP_LOCAL_CONFIG változóban megadott beállításfájl nem található.');
}

return $config;
