<?php

declare(strict_types=1);

/*
 * A párhuzamossági tesztek külön folyamata. Az első sor a feladat; a válasz soronként egy esemény:
 * ready (kapcsolatazonosító), paused, done (Outcome).
 */

use App\Core\Migrator;
use App\Domain\Inbound\NoticeRepository;
use App\Domain\Shared\DomainException;
use App\Domain\Stock\StockServices;
use Tests\Support\Environment;
use Tests\Support\FakeModules;
use Tests\Support\ImportCall;
use Tests\Support\InjectedFault;
use Tests\Support\Outcome;
use Tests\Support\StatementHook;
use Tests\Support\Worker;

require __DIR__ . '/../bootstrap.php';

$send = static function (string $event, mixed $value = null): void {
    fwrite(STDOUT, Worker::encode([$event, $value]) . "\n");
};
$waitForGo = static function (): void {
    if (fgets(STDIN) === false) {
        exit(1); // A szülő leállt.
    }
};

$job = Worker::decode((string) fgets(STDIN));
$migrations = $job['migrations'] ?? null;
$pdo = Environment::connect($migrations === null ? 'app' : 'migration');
$hook = StatementHook::attach($pdo);

if (($job['pauseAfter'] ?? null) !== null) {
    $hook->after = static function (string $sql) use ($job, $hook, $send, $waitForGo): void {
        if (str_contains($sql, $job['pauseAfter'])) {
            $hook->after = null;
            $send('paused');
            $waitForGo();
            if ($job['fail']) {
                throw new InjectedFault('Kiváltott hiba a véglegesítés előtt.');
            }
        }
    };
}

$send('ready', (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
$waitForGo();

$result = null;
$error = null;
try {
    if ($migrations !== null) {
        $result = (new Migrator($pdo, $migrations))->migrate(static function (): void {
        });
    } elseif ($job['call'] instanceof ImportCall) {
        $result = $job['call']->run($pdo);
    } else {
        $modules = new FakeModules(new NoticeRepository($pdo));
        $result = $job['call']->run(StockServices::create($pdo, $modules, $modules, $modules, $modules));
    }
} catch (Throwable $e) {
    $error = [
        'class' => $e::class,
        'code' => $e instanceof DomainException ? $e->errorCode : null,
        'message' => $e->getMessage(),
    ];
}
$send('done', new Outcome($result, $error, $hook->errors));
