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
    // Letöltött és kimenő fájlok, naplók, munkamenetek.
    'storage_root' => __DIR__ . '/../storage',
    'security' => [
        // A password_hash költsége; csak a tesztek csökkentik. Emelés után a fiók lenyomata a következő sikeres belépéskor
        // erősödik meg. Addig a hibás jelszó válaszideje rövidebb, mint az ismeretlen névé, vagyis elárulhatja, hogy a
        // fiók létezik; a rég nem használt fiókoknak ezért érdemes új ideiglenes jelszót adni. Inaktív fióknál az eltérés megmarad.
        'password_cost' => 12,
        // Fordított proxyk IP-címei. Az X-Forwarded-For fejléc csak ezektől számít, mástól a rendszer figyelmen kívül hagyja.
        'trusted_proxies' => [],
    ],
    'interface' => [
        // A LOCAL típusú csatornák gyökérmappája; a csatorna mappája ehhez képest értendő, és nem léphet ki belőle.
        'local_root' => '',
        // Ennél nagyobb fájl le sem töltődik. A tartalom korlátja kisebb, hogy a túl nagy fájlról is látható hiba készüljön.
        'max_download_bytes' => 20 * 1024 * 1024,
        // Egy bejövő vagy kimenő csatorna futásonkénti korlátja; a maradék a következő futásé, a korlát elérése naplózott.
        'max_files_per_channel' => 200,
        'max_seconds_per_channel' => 300,
        'max_file_bytes' => 5 * 1024 * 1024,
        'max_file_lines' => 2000,
        // Kimenő küldés: ennyi sikertelen próbálkozás után végleges a hiba, és kézi újraindítás kell. A várakozás az első
        // hiba után outbox_retry_seconds, utána kétszereződik a felső korlátig; az alapértékekkel összesen kb. 8,5 óra.
        'outbox_max_attempts' => 10,
        'outbox_retry_seconds' => 60,
        'outbox_max_retry_seconds' => 6 * 3600,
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
