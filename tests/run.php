<?php

declare(strict_types=1);

/*
 * Saját tesztfuttató.
 *
 *   GA_APP_LOCAL_CONFIG=<tesztbeállítás> php tests/run.php [szűrő]
 *
 * A szűrő a fájlnév és a tesztnév része, kis- és nagybetűtől függetlenül (pl. AC-07, Concurrency).
 * Kilépési kód: 0 sikeres, 1 bukott teszt, 2 nem indítható vagy a szűrőnek nincs találata.
 */

use Tests\Support\Environment;
use Tests\Support\Suite;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require __DIR__ . '/bootstrap.php';

try {
    $environment = Environment::open();
} catch (Throwable $e) {
    // Csak az üzenet: a hívási verem kapcsolati adatot is tartalmazhat.
    fwrite(STDERR, 'A tesztek nem indulnak: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}

$suite = new Suite($environment);
foreach (['Unit', 'Integration'] as $folder) {
    foreach (glob(__DIR__ . "/{$folder}/*Test.php") ?: [] as $file) {
        $suite->load($file);
    }
}

exit($suite->run($argv[1] ?? ''));
