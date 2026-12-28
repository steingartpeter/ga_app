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

    $test('hibánál a fájl „Hiba esetén” megjegyzése a lehetséges okot is kiírja', static function (string $dir, Migrator $m) use ($fails, $probe): void {
        file_put_contents("{$dir}/{$probe}", "-- Hiba esetén: előbb ki kell üríteni.\nSELECT * FROM nincs_ilyen_tabla");
        $fails('Lehetséges ok: előbb ki kell üríteni.', $m);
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

    $suite->integration('AC-158 Átállás: átvételi helyen álló készletnél érthető hibával megáll, adat nem változik', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $zone = $w->locations[$w->zone()];
        $file = '0054_alter_stock_no_receiving.sql';
        $directory = sys_get_temp_dir() . '/migrations_' . bin2hex(random_bytes(6));
        mkdir($directory);
        $probe = '9901_test_probe.sql';
        copy(__DIR__ . "/../../database/migrations/{$file}", "{$directory}/{$probe}");
        foreach (glob(__DIR__ . '/../../database/migrations/*.sql') as $path) {
            copy($path, "{$directory}/" . basename($path));
        }
        // Az átállás előtti séma és adat: a két tiltás nélkül, készlettel az átvételi helyen.
        $w->sql('ALTER TABLE stock DROP CHECK ck_stock_no_receiving');
        $w->sql('ALTER TABLE locations ALTER CHECK ck_locations_receiving_has_no_owner NOT ENFORCED');
        try {
            $w->sql('UPDATE locations SET owner_id = ? WHERE id = ?', [$owner, $zone]);
            $w->sql(
                "INSERT INTO stock (owner_id, item_id, location_id, location_type, stock_status, quantity)
                 VALUES (?, ?, ?, 'RECEIVING', 'AVAILABLE', 5)",
                [$owner, $item, $zone],
            );
            $before = $w->snapshot();
            $e = Assert::throws(MigrationException::class, static fn (): int
                => new Migrator($w->environment->admin, $directory)->migrate(static function (): void {
                }));
            Assert::contains('átvételi (RECEIVING) helyen még készlet áll', $e->getMessage());
            Assert::contains('Adat nem változott', $e->getMessage());
            $w->assertUnchanged($before, 'A megállt átállás adatot módosított');
        } finally {
            $w->sql('DELETE FROM stock');
            $w->sql('UPDATE locations SET owner_id = NULL WHERE id = ?', [$zone]);
            $w->sql('ALTER TABLE locations ALTER CHECK ck_locations_receiving_has_no_owner ENFORCED');
            $w->sql("ALTER TABLE stock ADD CONSTRAINT ck_stock_no_receiving CHECK (location_type <> 'RECEIVING')");
            array_map(unlink(...), glob("{$directory}/*"));
            rmdir($directory);
        }
    });

    /**
     * Egy átállási migráció régi sémán és régi adaton. Hibánál a migráció megáll, a séma és az adat változatlan; a tétel
     * lezárása után ugyanaz a fájl lefut, és a teljes sémát állítja vissza.
     */
    $upgrade = static function (World $w, string $directory, string $file, array $undo, callable $old, callable $check, callable $close): void {
        $tables = ['stock', 'locations', 'transfer_tasks', 'no_fit_reports', 'inbound_packages'];
        $schema = static function () use ($w, $tables): array {
            $found = [];
            foreach ($tables as $table) {
                $definition = preg_replace('/ AUTO_INCREMENT=\d+/', '', $w->rows("SHOW CREATE TABLE {$table}")[0]['Create Table']);
                // A szöveg karakterkészlet-jelölője a létrehozó kapcsolattól függ, a szabály része nem.
                $definition = preg_replace("/_(ascii|utf8mb4)'/", "'", $definition);
                $lines = array_map(static fn (string $line): string => rtrim($line, ','), explode("\n", $definition));
                sort($lines);
                $found[$table] = $lines;
            }

            return $found;
        };
        $source = __DIR__ . "/../../database/migrations/{$file}";
        copy($source, "{$directory}/9901_test_probe.sql");
        $migrator = new Migrator($w->environment->admin, $directory);
        $run = static fn (): int => $migrator->migrate(static function (): void {
        });
        $final = $schema();
        $applied = false;
        try {
            foreach ($undo as $sql) {
                $w->sql($sql);
            }
            $old();
            $oldSchema = $schema();
            $check($run, static fn (): mixed => Assert::same($oldSchema, $schema(), 'A megállt migráció a sémát módosította'));
            $close();
            Assert::same(1, $run());
            $applied = true;
            Assert::same($final, $schema(), 'Az újrafuttatott migráció más sémát adott');
        } finally {
            if (!$applied) {
                $close();
                $w->sql(file_get_contents($source));
            }
        }
    };
    /** Megáll: a kezelő teendőjét kiírja, adat és séma nem változik. */
    $stops = static fn (World $w, string $message): callable => static function (callable $run, callable $sameSchema) use ($w, $message): void {
        $before = $w->snapshot();
        $e = Assert::throws(MigrationException::class, $run);
        foreach (["Lehetséges ok: {$message}", 'Adat nem változott', 'az adatbázist nem változtatta meg'] as $text) {
            Assert::contains($text, $e->getMessage());
        }
        $w->assertUnchanged($before, 'A megállt átállás adatot módosított');
        $sameSchema();
    };

    $test('0055 régi, nyitott kivételes betárolásnál megáll; a lezárása után lefut, a feladat előzményként megmarad', static function (string $directory, Migrator $m, World $w) use ($upgrade, $stops): void {
        [$owner, $item] = $w->example();
        $user = $w->userId();
        [$operation] = $w->column('SELECT MIN(id) FROM stock_operations WHERE item_id = ? AND quantity = 40', [$item]);
        [$standard, $target, $zone] = [$w->locations['A'], $w->locations['B'], $w->locations[$w->zone()]];
        $upgrade(
            $w,
            $directory,
            '0055_alter_transfer_tasks_exception.sql',
            ['ALTER TABLE transfer_tasks DROP CHECK ck_transfer_tasks_report, DROP CHECK ck_transfer_tasks_exception,
                ADD CONSTRAINT ck_transfer_tasks_exception CHECK (
                    (no_fit_report_id IS NULL) = (putaway_operation_id IS NULL)
                    AND (no_fit_report_id IS NULL) = (outstanding_location_id IS NULL)
                    AND (no_fit_report_id IS NULL) = (outstanding_quantity IS NULL)
                    AND (no_fit_report_id IS NULL OR (task_type = \'FULL\' AND outstanding_quantity <= quantity))
                )'],
            static function () use ($w, $owner, $item, $user, $operation, $standard, $target, $zone): void {
                $w->sql("INSERT INTO no_fit_reports (owner_id, item_id, receiving_location_id, standard_location_id, quantity, status, reported_by, closed_by, closed_at)
                    VALUES (?, ?, ?, ?, 40, 'RESOLVED', ?, ?, UTC_TIMESTAMP(3))", [$owner, $item, $zone, $standard, $user, $user]);
                $w->sql("INSERT INTO transfer_tasks (task_type, owner_id, item_id, source_location_id, target_location_id, source_stock_status,
                        target_stock_status, quantity, no_fit_report_id, putaway_operation_id, outstanding_location_id, outstanding_quantity, started_by)
                    SELECT 'FULL', owner_id, item_id, standard_location_id, ?, 'AVAILABLE', 'AVAILABLE', 40, id, ?, receiving_location_id, 40, ?
                    FROM no_fit_reports", [$target, $operation, $user]);
            },
            $stops($w, 'a korábbi folyamat szerint indított, még nyitott áthelyezés van'),
            static fn () => $w->sql("UPDATE transfer_tasks SET status = 'CANCELLED', closed_by = ?, closed_at = UTC_TIMESTAMP(3) WHERE status = 'PENDING'", [$user]),
        );
        Assert::same([[$operation, $zone, 40]], array_map(array_values(...), $w->rows('SELECT putaway_operation_id, outstanding_location_id, outstanding_quantity FROM transfer_tasks')));
    });

    $test('0056 tulajdonossal bíró átvételi helynél megáll; a kivizsgálása után lefut', static function (string $directory, Migrator $m, World $w) use ($upgrade, $stops): void {
        [$owner, $zone] = [$w->owner('T1'), $w->locations[$w->zone()]];
        $upgrade(
            $w,
            $directory,
            '0056_alter_locations_receiving_owner.sql',
            ['ALTER TABLE locations DROP CHECK ck_locations_receiving_has_no_owner'],
            static fn () => $w->sql('UPDATE locations SET owner_id = ? WHERE id = ?', [$owner, $zone]),
            $stops($w, 'egy átvételi (RECEIVING) hely üres, mégis tulajdonosa van'),
            static fn () => $w->sql('UPDATE locations SET owner_id = NULL WHERE id = ?', [$zone]),
        );
    });

    $test('0058 régi, nyitott jelzésnél megáll; a visszavonása után lefut, a jelzés előzményként megmarad', static function (string $directory, Migrator $m, World $w) use ($upgrade, $stops): void {
        [$owner, $item] = $w->example();
        $user = $w->userId();
        $zone = $w->locations[$w->zone()];
        $upgrade(
            $w,
            $directory,
            '0058_alter_no_fit_reports_package.sql',
            ['ALTER TABLE no_fit_reports DROP CHECK ck_no_fit_reports_package, DROP FOREIGN KEY fk_no_fit_reports_package,
                DROP FOREIGN KEY fk_no_fit_reports_receiving',
                'ALTER TABLE no_fit_reports DROP KEY ix_no_fit_reports_package, DROP COLUMN package_id, MODIFY COLUMN receiving_location_id BIGINT UNSIGNED NOT NULL',
                'ALTER TABLE no_fit_reports ADD CONSTRAINT fk_no_fit_reports_receiving FOREIGN KEY (receiving_location_id) REFERENCES locations (id) ON DELETE RESTRICT'],
            static fn () => $w->sql('INSERT INTO no_fit_reports (owner_id, item_id, receiving_location_id, standard_location_id, quantity, reported_by)
                VALUES (?, ?, ?, ?, 40, ?)', [$owner, $item, $zone, $w->locations['A'], $user]),
            $stops($w, 'a korábbi folyamat szerint feladott, még nyitott „nem fér el” jelzés van'),
            static fn () => $w->sql("UPDATE no_fit_reports SET status = 'CANCELLED', closed_by = ?, closed_at = UTC_TIMESTAMP(3) WHERE status = 'OPEN'", [$user]),
        );
        Assert::same([['CANCELLED', null, $zone]], array_map(array_values(...), $w->rows('SELECT status, package_id, receiving_location_id FROM no_fit_reports')));
    });

    $test('0057 után a régi, átvett kolli zóna nélkül is betárolható, készre jelenthető, és a szállítmánya befejezhető', static function (string $directory, Migrator $m, World $w) use ($upgrade): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('N', 'NEW_PART');
        $package = $w->package($owner, [[$item, 5]]);
        $old = $w->rows('SELECT id, notice_id, package_number, status, arrived_by, arrived_at FROM inbound_packages');
        $upgrade(
            $w,
            $directory,
            '0057_alter_inbound_packages_done.sql',
            ['ALTER TABLE inbound_packages DROP FOREIGN KEY fk_inbound_packages_zone, DROP FOREIGN KEY fk_inbound_packages_zone_type,
                DROP FOREIGN KEY fk_inbound_packages_done_by, DROP CHECK ck_inbound_packages_done, DROP CHECK ck_inbound_packages_status,
                DROP CHECK ck_inbound_packages_arrived',
                "ALTER TABLE inbound_packages DROP KEY ix_inbound_packages_status, DROP KEY ix_inbound_packages_zone,
                DROP KEY ix_inbound_packages_done_by, DROP COLUMN arrived_zone_type, DROP COLUMN done_at, DROP COLUMN done_by, DROP COLUMN zone_location_id,
                ADD CONSTRAINT ck_inbound_packages_status CHECK (status IN ('EXPECTED', 'ARRIVED')),
                ADD CONSTRAINT ck_inbound_packages_arrived CHECK (
                    (status = 'ARRIVED') = (arrived_at IS NOT NULL) AND (status = 'ARRIVED') = (arrived_by IS NOT NULL)
                )"],
            static fn () => null,
            static fn () => null,
            static fn () => null,
        );
        Assert::same($old, $w->rows('SELECT id, notice_id, package_number, status, arrived_by, arrived_at FROM inbound_packages'));
        Assert::same([null], $w->column('SELECT zone_location_id FROM inbound_packages'));
        $w->do('warehouse_worker', 'receive', $package, 'P-1', 'N', 5);
        $w->do('warehouse_worker', 'finishPackage', $package);
        $w->do('warehouse_worker', 'finishReceiving', $w->shipmentOf($package));
        Assert::same(['CLOSED', [5, 0]], [$w->noticeStatus($w->noticeOf($package)), $w->stock($item, 'N')]);
    });

    $suite->integration('Átállás: a docs/adatbazis.md előzetes ellenőrzése lefut, és a négy akadályt számolja', static function (World $w): void {
        preg_match('/```sql\n(SELECT\n.+?owned_receiving_locations;)\n```/s', file_get_contents(__DIR__ . '/../../docs/adatbazis.md'), $match);
        $w->example();
        Assert::same([[0, 0, 0, 0]], array_map(array_values(...), $w->rows($match[1])));
        $w->reportNoFit();
        Assert::same([[0, 1, 0, 0]], array_map(array_values(...), $w->rows($match[1])));
        $w->do('trouble_shooter', 'resolveNoFit', $w->column('SELECT id FROM no_fit_reports')[0], 'B');
        Assert::same([[1, 0, 0, 0]], array_map(array_values(...), $w->rows($match[1])));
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
