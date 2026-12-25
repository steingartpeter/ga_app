<?php

declare(strict_types=1);

/*
 * Bejövő kolli listák letöltése és feldolgozása, cronból.
 *
 *   php bin/import.php
 *
 * Kilépési kód:
 *   0  lefutott; hibás tartalmú fájl is lehetett, azt a felületi lista mutatja
 *   1  technikai hiba legalább egy csatornánál vagy fájlnál (részletek: storage/logs), a többi feldolgozva
 *   2  hibás paraméter, vagy a folyamat nem tudott elindulni
 *   3  már fut egy példány, ez a futás nem csinált semmit
 */

use App\Core\Database;
use App\Core\ProcessLock;
use App\Domain\Inbound\InboundServices;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require __DIR__ . '/../src/autoload.php';

try {
    if ($argc !== 1) {
        throw new RuntimeException('Használat: php bin/import.php');
    }
    $config = require __DIR__ . '/../config/config.php';
    $pdo = Database::connect($config['database']['app']);

    $lock = new ProcessLock($pdo);
    if (!$lock->acquire('inbound-import')) {
        fwrite(STDERR, 'Már fut egy beolvasás, ez a példány leáll.' . PHP_EOL);
        exit(3);
    }

    $report = InboundServices::create($pdo, $config)->import->run();
    echo "Új fájl: {$report->registered}, ismételt: {$report->duplicates}, feldolgozva: {$report->processed}, "
        . "hibás: {$report->failed}, várakozik: {$report->waiting}, technikai hiba: {$report->problems}.", PHP_EOL;
    exit($report->problems === 0 ? 0 : 1);
} catch (Throwable $e) {
    // Csak az üzenet: a hívási verem kapcsolati adatot is tartalmazhat.
    fwrite(STDERR, 'HIBA: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}
