<?php

declare(strict_types=1);

/*
 * Adatbázis-migrációk.
 *
 *   php bin/migrate.php                              a hiányzó migrációk futtatása
 *   php bin/migrate.php status                       állapotlista
 *   php bin/migrate.php resolve NNNN applied|pending megszakadt migráció lezárása
 */

use App\Core\Database;
use App\Core\MigrationException;
use App\Core\Migrator;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../src/autoload.php';

try {
    $arguments = array_slice($argv, 1);
    $command = $arguments[0] ?? 'migrate';
    $valid = match ($command) {
        'migrate', 'status' => count($arguments) <= 1,
        'resolve' => count($arguments) === 3
            && preg_match('/^\d{4}$/', $arguments[1]) === 1
            && in_array($arguments[2], ['applied', 'pending'], true),
        default => false,
    };
    if (!$valid) {
        throw new MigrationException('Használat: php bin/migrate.php [status | resolve NNNN applied|pending]');
    }

    $config = require __DIR__ . '/../config/config.php';
    $migrator = new Migrator(
        Database::connect($config['database']['migration']),
        __DIR__ . '/../database/migrations',
    );

    if ($command === 'status') {
        foreach ($migrator->status() as $row) {
            echo $row['name'], '  ', $row['status'], PHP_EOL;
        }
    } elseif ($command === 'resolve') {
        $migrator->resolve($arguments[1], $arguments[2] === 'applied');
        echo "A(z) {$arguments[1]} migráció lezárva.", PHP_EOL;
    } else {
        $count = $migrator->migrate(static function (string $name): void {
            echo 'Lefutott: ', $name, PHP_EOL;
        });
        echo $count === 0 ? 'Nincs új migráció.' : "Kész, {$count} migráció futott le.", PHP_EOL;
    }
} catch (Throwable $e) {
    // Csak az üzenet: a hívási verem kapcsolati adatot is tartalmazhat.
    fwrite(STDERR, 'HIBA: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
