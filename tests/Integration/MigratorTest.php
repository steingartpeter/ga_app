<?php

declare(strict_types=1);

use App\Core\MigrationException;
use App\Core\Migrator;
use Tests\Support\Assert;
use Tests\Support\Suite;
use Tests\Support\Worker;
use Tests\Support\World;

/**
 * A futtató a migrációs mappa ideiglenes másolatán fut a tesztadatbázison. A próbafájlok nem
 * változtatnak sémát, a 99-es sorszámú bejegyzéseiket a takarítás törli.
 */
return static function (Suite $suite): void {
    /** @param callable(string, Migrator, World): void $body a mappa másolatát kapja */
    $test = static function (string $name, callable $body) use ($suite): void {
        $suite->integration("Migrator: {$name}", static function (World $w) use ($body): void {
            $directory = sys_get_temp_dir() . '/migrations_' . bin2hex(random_bytes(6));
            mkdir($directory);
            $recorded = $w->rows('SELECT * FROM schema_migrations ORDER BY version');
            try {
                foreach (glob(__DIR__ . '/../../database/migrations/*.sql') as $file) {
                    copy($file, "{$directory}/" . basename($file));
                }
                $body($directory, new Migrator($w->environment->admin, $directory), $w);
            } finally {
                array_map(unlink(...), glob("{$directory}/*"));
                rmdir($directory);
                $w->sql("DELETE FROM schema_migrations WHERE name LIKE '99%\\_test\\_probe.sql'");
            }
            Assert::same($recorded, $w->rows('SELECT * FROM schema_migrations ORDER BY version'), 'A nyilvántartás megváltozott');
        });
    };
    $fails = static function (string $message, Migrator $migrator): void {
        $e = Assert::throws(MigrationException::class, static fn (): int => $migrator->migrate(static function (): void {
        }));
        Assert::contains($message, $e->getMessage());
    };
    $probe = '9901_test_probe.sql';

    $test('változatlan mappánál nincs teendő', static function (string $dir, Migrator $m): void {
        Assert::same(0, $m->migrate(static function (): void {
        }));
        Assert::same(['APPLIED'], array_values(array_unique(array_column($m->status(), 'status'))));
    });

    $test('módosított fájlnál megáll, az újat sem futtatja le', static function (string $dir, Migrator $m, World $w) use ($fails, $probe): void {
        file_put_contents("{$dir}/0008_seed_roles.sql", "\n-- módosítás", FILE_APPEND);
        file_put_contents("{$dir}/{$probe}", 'DO 0');
        $fails('0008_seed_roles.sql migráció tartalma megváltozott', $m);
        Assert::same(0, $w->count('schema_migrations', "version = '9901'"));
        Assert::contains('megváltozott', json_encode($m->status(), JSON_UNESCAPED_UNICODE));
    });

    $test('az eltérő sorvég nem módosítás', static function (string $dir, Migrator $m): void {
        $file = "{$dir}/0008_seed_roles.sql";
        file_put_contents($file, str_replace("\n", "\r\n", file_get_contents($file)));
        Assert::same(0, $m->migrate(static function (): void {
        }));
    });

    $test('hiányzó fájlnál megáll', static function (string $dir, Migrator $m) use ($fails): void {
        unlink("{$dir}/0008_seed_roles.sql");
        $fails('0008_seed_roles.sql migráció fájlja hiányzik', $m);
        Assert::contains('hiányzik', json_encode($m->status(), JSON_UNESCAPED_UNICODE));
    });

    $test('utólag beszúrt kisebb sorszámnál megáll', static function (string $dir, Migrator $m) use ($fails): void {
        file_put_contents("{$dir}/0000_test_probe.sql", 'DO 0');
        $fails('sorszáma kisebb', $m);
    });

    $test('hibás fájlnévnél és azonos sorszámnál megáll', static function (string $dir, Migrator $m) use ($fails): void {
        file_put_contents("{$dir}/9901-rossz.sql", 'DO 0');
        $fails('Hibás migrációs fájlnév', $m);
        unlink("{$dir}/9901-rossz.sql");
        file_put_contents("{$dir}/0021_test_probe.sql", 'DO 0');
        $fails('sorszáma azonos', $m);
    });

    $test('az új fájl egyszer fut le', static function (string $dir, Migrator $m) use ($probe): void {
        file_put_contents("{$dir}/{$probe}", 'DO 0');
        $applied = [];
        $collect = static function (string $name) use (&$applied): void {
            $applied[] = $name;
        };
        Assert::same([1, 0], [$m->migrate($collect), $m->migrate($collect)]);
        Assert::same([$probe], $applied);
    });

    $test('hibás utasítás nem marad bejegyezve, javítás után lefut', static function (string $dir, Migrator $m, World $w) use ($fails, $probe): void {
        file_put_contents("{$dir}/{$probe}", 'SELECT * FROM nincs_ilyen_tabla');
        $fails('hibára futott', $m);
        Assert::same(0, $w->count('schema_migrations', "version = '9901'"));
        file_put_contents("{$dir}/{$probe}", 'DO 0');
        Assert::same(1, $m->migrate(static function (): void {
        }));
    });

    $test('több utasítást egyetlen fájlban elutasít, az első sem hajtódik végre', static function (string $dir, Migrator $m, World $w) use ($fails, $probe): void {
        file_put_contents("{$dir}/{$probe}", "INSERT INTO owners (code, name) VALUES ('X', 'X'); DO 0");
        $fails('hibára futott', $m);
        Assert::same(0, $w->count('owners'));
    });

    $test('futás közben leállt folyamat után megáll, és csak lezárás után folytatható', static function (string $dir, Migrator $m, World $w) use ($fails, $probe): void {
        $w->owner('T1');
        file_put_contents("{$dir}/{$probe}", "UPDATE owners SET name = 'lefutott' WHERE code = 'T1'");
        $control = $w->environment->control;
        $control->beginTransaction();
        $control->query('SELECT id FROM owners FOR UPDATE')->fetchAll();
        $worker = Worker::start(['migrations' => $dir]);
        try {
            $worker->go();
            $worker->waitUntilBlocked($control);
        } finally {
            $worker->stop(); // SIGKILL az utasítás végrehajtása közben.
        }
        $control->rollBack();
        // A szerver befejezi az árva utasítást, és csak ezután engedi el a migrációs zárat.
        $lock = "CONCAT('migrate:', SHA1(DATABASE()))";
        Assert::same(1, (int) $control->query("SELECT GET_LOCK({$lock}, 20)")->fetchColumn());
        $fails('Már fut egy másik migráció', $m);
        $control->query("SELECT RELEASE_LOCK({$lock})")->fetchAll();

        $fails('korábban megszakadt', $m);
        Assert::throws(MigrationException::class, static fn (): null => $m->resolve('0008', true));
        $sql = file_get_contents("{$dir}/{$probe}");
        file_put_contents("{$dir}/{$probe}", 'DO 0');
        $changed = Assert::throws(MigrationException::class, static fn (): null => $m->resolve('9901', true));
        Assert::contains('megváltozott', $changed->getMessage());
        file_put_contents("{$dir}/{$probe}", $sql);
        $m->resolve('9901', false);
        Assert::same(1, $m->migrate(static function (): void {
        }));
    });

    $suite->integration('Kapcsolat: szigorú sql_mode, UTC, valódi előkészített utasítás, egy hívás egy utasítás', static function (World $w): void {
        $pdo = $w->environment->app;
        $session = $pdo->query('SELECT @@SESSION.sql_mode AS mode, @@SESSION.time_zone AS zone')->fetch();
        Assert::contains('STRICT_TRANS_TABLES', $session['mode']);
        Assert::same('+00:00', $session['zone']);
        Assert::same(false, (bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));
        Assert::throws(PDOException::class, static fn (): mixed => $pdo->exec('DO 0; DO 0'));
    });
};
