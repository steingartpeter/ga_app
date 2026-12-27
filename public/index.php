<?php

declare(strict_types=1);

/* Front controller: az egyetlen webről futtatható PHP-fájl. */

use App\Core\Database;
use App\Core\Logger;
use App\Core\Request;
use App\Http\HttpServices;

// A hiba részlete soha nem kerülhet a válaszba, akkor sem, ha a PHP beállítása megengedné.
ini_set('display_errors', '0');
error_reporting(E_ALL);

require __DIR__ . '/../src/autoload.php';

set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if ((error_reporting() & $level) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $level, $file, $line);
});

$request = Request::fromGlobals();
$logger = null;
try {
    $response = HttpServices::assets()->respond($request);
    if ($response === null) {
        $config = require __DIR__ . '/../config/config.php';
        $logger = new Logger("{$config['storage_root']}/logs", 'web');
        $response = HttpServices::create(Database::connect($config['database']['app']), $config)->kernel->handle($request);
    }
} catch (Throwable $e) {
    // Hiányzó beállítás vagy el nem érhető adatbázis.
    $response = HttpServices::errors($logger)->respond($request, $e)->secured();
}
$response->send($request->method !== 'HEAD');
