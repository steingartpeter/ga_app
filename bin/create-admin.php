<?php

declare(strict_types=1);

/*
 * Az első adminisztrátor létrehozása, vagy új ideiglenes jelszó egy adminnak.
 *
 *   php bin/create-admin.php <felhasználónév> <megjelenített név>   csak ha még nincs aktív admin
 *   php bin/create-admin.php --reset <felhasználónév>               ha a felületen senki nem tud segíteni
 *
 * Az ideiglenes jelszót a rendszer adja, és egyszer, a képernyőre írja ki; 72 óráig érvényes, és az első belépéskor le
 * kell cserélni. A kimenetet ne irányítsd fájlba. Kilépési kód: 0 sikeres, 2 hiba, 3 már fut egy példány.
 */

use App\Core\Database;
use App\Core\ProcessLock;
use App\Domain\User\UserServices;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require __DIR__ . '/../src/autoload.php';

try {
    $arguments = array_slice($argv, 1);
    if (count($arguments) !== 2) {
        throw new RuntimeException(
            "Használat:\n  php bin/create-admin.php <felhasználónév> <megjelenített név>\n"
            . '  php bin/create-admin.php --reset <felhasználónév>',
        );
    }
    $config = require __DIR__ . '/../config/config.php';
    $pdo = Database::connect($config['database']['app']);
    // Két egyszerre indított példány két első admint hozhatna létre.
    if (!(new ProcessLock($pdo))->acquire('create-admin')) {
        fwrite(STDERR, 'Már fut egy példány, ez leáll.' . PHP_EOL);
        exit(3);
    }

    $bootstrap = UserServices::create($pdo, $config)->bootstrap;
    $issued = $arguments[0] === '--reset'
        ? $bootstrap->resetPassword($arguments[1])
        : $bootstrap->createFirst($arguments[0], $arguments[1]);
    $expires = $issued->expiresAt->setTimezone(new DateTimeZone($config['display_timezone']))->format('Y-m-d H:i');
    echo "Ideiglenes jelszó: {$issued->password}", PHP_EOL,
        "Érvényes: {$expires}. Később nem olvasható vissza; az első belépéskor le kell cserélni.", PHP_EOL;
} catch (Throwable $e) {
    // Csak az üzenet: a hívási verem kapcsolati adatot is tartalmazhat.
    fwrite(STDERR, 'HIBA: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}
