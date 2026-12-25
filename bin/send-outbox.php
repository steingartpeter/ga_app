<?php

declare(strict_types=1);

/*
 * Kimenő fájlok küldése az outbox_messages táblából, cronból.
 *
 *   php bin/send-outbox.php
 *
 * Kilépési kód:
 *   0  lefutott, minden esedékes küldés sikerült
 *   1  legalább egy küldés vagy csatorna hibára futott (részletek: storage/logs és a felületi lista)
 *   2  hibás paraméter, vagy a folyamat nem tudott elindulni
 *   3  már fut egy példány, ez a futás nem csinált semmit
 */

use App\Core\Database;
use App\Core\ProcessLock;
use App\Interface\Outbox\OutboxServices;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require __DIR__ . '/../src/autoload.php';

try {
    if ($argc !== 1) {
        throw new RuntimeException('Használat: php bin/send-outbox.php');
    }
    $config = require __DIR__ . '/../config/config.php';
    $pdo = Database::connect($config['database']['app']);

    $lock = new ProcessLock($pdo);
    if (!$lock->acquire('outbox-send')) {
        fwrite(STDERR, 'Már fut egy küldés, ez a példány leáll.' . PHP_EOL);
        exit(3);
    }

    $report = OutboxServices::create($pdo, $config)->sender->run();
    echo "Elküldve: {$report->sent}, később ismétlődik: {$report->postponed}, végleg sikertelen: {$report->failed}, "
        . "technikai hiba: {$report->problems}.", PHP_EOL;
    exit($report->postponed + $report->failed + $report->problems === 0 ? 0 : 1);
} catch (Throwable $e) {
    // Csak az üzenet: a hívási verem kapcsolati adatot is tartalmazhat.
    fwrite(STDERR, 'HIBA: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}
