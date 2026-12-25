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
    // Letöltött és kimenő fájlok, naplók.
    'storage_root' => __DIR__ . '/../storage',
    'interface' => [
        // A LOCAL típusú csatornák gyökérmappája; a csatorna mappája ehhez képest értendő, és nem léphet ki belőle.
        'local_root' => '',
        // Ennél nagyobb fájl le sem töltődik. A tartalom korlátja kisebb, hogy a túl nagy fájlról is látható hiba készüljön.
        'max_download_bytes' => 20 * 1024 * 1024,
        // Egy csatorna futásonkénti korlátja; a maradék a következő futásban jön, a korlát elérése a naplóban látszik.
        'max_files_per_channel' => 200,
        'max_seconds_per_channel' => 300,
        'max_file_bytes' => 5 * 1024 * 1024,
        'max_file_lines' => 2000,
        // interface_channels.secret_key => belépési adatok; kizárólag a local.php-ban tölthető ki.
        'secrets' => [],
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
