<?php

declare(strict_types=1);

use Tests\Support\Assert;
use Tests\Support\Inbox;
use Tests\Support\InjectedFault;
use Tests\Support\Suite;
use Tests\Support\World;

/* A fájlfogadás ellenállósága: eltávolíthatatlan, túl sok, túl nagy vagy a folyamatot megszakító fájl. */
return static function (Suite $suite): void {
    /** @return list<int|string|null> */
    $state = static fn (World $w): array => [
        $w->inbox()->file()['status'], $w->inbox()->file()['attempt_count'], $w->count('inbound_files'),
        $w->count('inbound_file_errors'), $w->count('audit_log'), $w->count('inbound_notices'),
    ];

    // ---------------------------------------------------------------- Eltávolíthatatlan távoli fájl

    foreach (['RENAME', 'STABLE_SIZE'] as $completeness) {
        foreach (['PROCESSED', 'FAILED', 'REJECTED'] as $status) {
            $suite->integration("Törölhetetlen távoli fájl, {$status}, {$completeness}: több futás sem változtat rajta", static function (World $w) use ($state, $completeness, $status): void {
                $w->inbox()->example();
                $w->sql('UPDATE interface_channels SET completeness = ?', [$completeness]);
                $content = Inbox::fixture(replace: $status === 'PROCESSED' ? [] : ['DEMO100' => 'NINCS']);
                $path = $w->inbox()->put('minta.csv', $content);
                touch($path, time() - 100);
                chmod(dirname($path), 0500);
                if ($completeness === 'STABLE_SIZE') {
                    $w->inbox()->run();
                }
                Assert::same(1, $w->inbox()->run()->problems, 'A sikertelen törlés technikai hiba');
                if ($status === 'REJECTED') {
                    $w->inbox()->services()->files->reject($w->actor('admin'), $w->inbox()->file()['id'], 'Téves küldés');
                }
                Assert::same($status, $w->inbox()->file()['status']);
                $before = $state($w);
                for ($i = 0; $i < 3; $i++) {
                    $report = $w->inbox()->run();
                    Assert::same([0, 0, 0, 0, 1], [
                        $report->registered, $report->duplicates, $report->processed, $report->failed, $report->problems,
                    ]);
                    Assert::same($before, $state($w));
                }
                Assert::contains('nem távolítható el', $w->inbox()->log());

                // Megjavult jogosultság: a fájl eltűnik, a rekord változatlan.
                chmod(dirname($path), 0700);
                Assert::same(0, $w->inbox()->run()->problems);
                Assert::same([false, 0], [file_exists($path), $w->count('interface_remote_files')]);
                Assert::same($before, $state($w));
            });
        }
    }

    $suite->integration('Törölhetetlen, elvetett fájl felülírása azonos tartalommal valódi beküldés: egyszer indít újra', static function (World $w): void {
        $w->inbox()->example();
        $content = Inbox::fixture(replace: ['DEMO100' => 'NINCS']);
        $path = $w->inbox()->put('minta.csv', $content);
        touch($path, time() - 100);
        chmod(dirname($path), 0500);
        $w->inbox()->run();
        $w->inbox()->services()->files->reject($w->actor('admin'), $w->inbox()->file()['id'], 'Téves küldés');
        file_put_contents($path, $content);
        touch($path, time() - 50);
        for ($i = 0; $i < 3; $i++) {
            $w->inbox()->run();
            Assert::same(['FAILED', 2], [$w->inbox()->file()['status'], $w->inbox()->file()['attempt_count']]);
        }
        Assert::same(1, $w->count('audit_log', "action = 'inbound_file.resubmit'"));
    });

    $suite->integration('Hiányzó helyi példány pótlása: az állapotváltás utáni megszakadás sem veszíti el a tartalmat', static function (World $w): void {
        $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture(replace: ['DEMO100' => 'NINCS']));
        $w->inbox()->run();
        $file = $w->inbox()->file();
        unlink("{$w->inbox()->root}/storage/error/{$file['stored_name']}");
        $w->inbox()->put('ujra.csv', Inbox::fixture(replace: ['DEMO100' => 'NINCS']));
        // A tranzakció utolsó utasításánál már a helyén kell lennie: innen bármikor megszakadhat a folyamat.
        $stored = [];
        $w->environment->hook->after = static function (string $sql, mixed ...$_) use ($w, &$stored): void {
            if (str_contains($sql, 'INSERT INTO audit_log')) {
                $stored[] = $w->inbox()->stored('inbound');
            }
        };
        $w->inbox()->run();
        $w->environment->hook->after = null;
        Assert::same([[$file['stored_name']]], $stored);
        Assert::same(['FAILED', 2], [$w->inbox()->file()['status'], $w->inbox()->file()['attempt_count']]);
        Assert::same(0, $w->count('inbound_file_errors', "code = 'FILE_UNAVAILABLE'"));
    });

    $suite->integration('Archiválás 255 bájtos távoli névvel is, két azonos kezdetű fájllal', static function (World $w): void {
        $w->inbox()->example();
        mkdir($w->inbox()->remote('kesz'));
        $w->sql("UPDATE interface_channels SET after_download = 'ARCHIVE', remote_archive_directory = 'minta/kesz'");
        $names = [str_repeat('é', 125) . 'a.csv', str_repeat('é', 125) . 'b.csv'];
        Assert::same(255, strlen($names[0]));
        $w->inbox()->put($names[0], Inbox::fixture());
        $w->inbox()->put($names[1], Inbox::fixture('colli_list_two_shipments', ['500001' => '600001', '9001' => '7001', '8001' => '7002']));
        $report = $w->inbox()->run();
        Assert::same([2, 0], [$report->processed, $report->problems]);
        $archived = array_values(array_diff(scandir($w->inbox()->remote('kesz')), ['.', '..']));
        Assert::same(2, count($archived));
        foreach ($archived as $name) {
            Assert::true(strlen($name) <= 255 && mb_check_encoding($name, 'UTF-8'), 'Hibás archív név.');
        }
    });

    $suite->integration('Tárolhatatlan módosítási idejű távoli fájl: érthető hiba, letöltés és törlés nélkül', static function (World $w): void {
        $w->inbox()->example();
        $path = $w->inbox()->put('minta.csv', Inbox::fixture());
        Assert::true(touch($path, -10), 'Az idő nem állítható be.');
        $w->inbox()->put('jo.csv', Inbox::fixture(replace: ['500001' => '500009']));
        $report = $w->inbox()->run();
        Assert::same([1, 1], [$report->processed, $report->problems]);
        Assert::true(file_exists($path), 'A fájl eltűnt.');
        Assert::contains('módosítási idejét', $w->inbox()->log());
    });

    // ---------------------------------------------------------------- Futásonkénti korlátok

    /** @return list<string> */
    $fill = static function (World $w, int $count, string $channel = 'minta'): void {
        for ($i = 0; $i < $count; $i++) {
            $w->inbox()->put("f{$i}.csv", Inbox::fixture(replace: ['500001' => "60{$i}", '9001' => "70{$i}"]), $channel);
        }
    };

    $suite->integration('Csatornánkénti fájlkorlát: a maradék a következő futásban jön, a korlát naplózva', static function (World $w) use ($fill): void {
        [$t1] = $w->inbox()->example();
        $w->inbox()->channel('masik', [$t1 => ['10001', null]]);
        $w->inbox()->settings = ['max_files_per_channel' => 2];
        $fill($w, 5);
        $w->inbox()->put('x.csv', Inbox::fixture(), 'masik');
        Assert::same(3, $w->inbox()->run()->processed, 'A másik csatorna saját kerettel fut');
        Assert::contains('"remaining":3', $w->inbox()->log());
        Assert::same([2, 1, 0], [$w->inbox()->run()->processed, $w->inbox()->run()->processed, $w->inbox()->run()->processed]);
    });

    $suite->integration('Tartósan hibás távoli fájlok nem szorítják ki végleg a jókat', static function (World $w): void {
        $w->inbox()->example();
        $w->inbox()->settings = ['max_files_per_channel' => 2];
        for ($i = 0; $i < 4; $i++) {
            symlink('/nincs', $w->inbox()->remote("a{$i}.csv"));
        }
        $w->inbox()->put('z.csv', Inbox::fixture());
        for ($i = 0; $i < 200 && $w->count('inbound_notices') === 0; $i++) {
            $w->inbox()->run();
        }
        Assert::same(1, $w->count('inbound_notices'));
    });

    $suite->integration('Lejárt időkeret: letöltés nincs, a várakozó fájl mégis feldolgozódik', static function (World $w): void {
        $w->inbox()->example();
        $w->inbox()->settings = ['max_seconds_per_channel' => 0];
        $id = $w->inbox()->received(Inbox::fixture());
        $path = $w->inbox()->put('minta.csv', Inbox::fixture(replace: ['500001' => '500009']));
        $report = $w->inbox()->run();
        Assert::same([1, 0, 0], [$report->processed, $report->registered, $report->problems]);
        Assert::same(['PROCESSED', true], [$w->inbox()->file($id)['status'], file_exists($path)]);
        Assert::contains('"level":"WARNING"', $w->inbox()->log());
    });

    $suite->integration('A letöltött fájl nem vár a következő csatornára', static function (World $w): void {
        [$t1] = $w->inbox()->example();
        $w->inbox()->channel('masik', [$t1 => ['10001', null]]);
        $w->inbox()->put('elso.csv', Inbox::fixture());
        $w->inbox()->put('masodik.csv', Inbox::fixture(replace: ['500001' => '500009', '9001' => '9009']), 'masik');
        $statuses = [];
        $w->environment->hook->after = static function (string $sql) use ($w, &$statuses): void {
            if (str_contains($sql, 'INSERT INTO inbound_files')) {
                $statuses[] = $w->column('SELECT status FROM inbound_files ORDER BY id');
            }
        };
        Assert::same(2, $w->inbox()->run()->processed);
        Assert::same([[], ['PROCESSED']], $statuses);
    });

    $suite->integration('Túl hosszú távoli lista: az eleje feldolgozódik, a korlát naplózva', static function (World $w): void {
        $w->inbox()->example();
        // 4600 darab, 240 bájtos név: több mint 1 MB. A tartalmuk mindegy, a nevük nem illeszkedik a mintára.
        for ($i = 0; $i < 4600; $i++) {
            touch($w->inbox()->remote(str_pad("{$i}-", 240, 'x')));
        }
        $report = $w->inbox()->run();
        Assert::same([0, 0], [$report->registered, $report->problems]);
        Assert::contains('listája túl hosszú', $w->inbox()->log());
    });

    // ---------------------------------------------------------------- A folyamatot megszakító fájl

    $suite->integration('5 MB-os, csak pontosvesszőből álló sor 128 MB memóriával: hibás fájl, a többi feldolgozódik', static function (World $w): void {
        $w->inbox()->example();
        $w->inbox()->put('a.csv', str_repeat(';', 5 * 1024 * 1024));
        $w->inbox()->put('b.csv', str_repeat('x', 5 * 1024 * 1024 - 1) . ';');
        $w->inbox()->put('c.csv', str_repeat('9', 5 * 1024 * 1024 - 20) . ';1;1;1;1;1;1;1;C1;');
        $w->inbox()->put('d.csv', Inbox::fixture());
        [$code, $output] = $w->inbox()->command(['-d', 'memory_limit=128M']);
        Assert::same(0, $code, $output);
        Assert::contains('feldolgozva: 1, hibás: 3', $output);
        Assert::same(['FIELD_COUNT'], $w->column(
            "SELECT e.code FROM inbound_file_errors e JOIN inbound_files f ON f.id = e.inbound_file_id WHERE f.original_name = 'a.csv'",
        ));
    });

    $suite->integration('Ötször megszakadt feldolgozás után a fájl hibás; a többit közben nem tartja fel; újraindítva új keretet kap', static function (World $w): void {
        $w->inbox()->example();
        $bad = $w->inbox()->received(Inbox::fixture());
        $break = static function () use ($w): void {
            $w->environment->hook->after = static function (string $sql) use ($w): void {
                if (str_contains($sql, 'INSERT INTO inbound_lines') && $w->environment->app->query("SELECT 1 FROM inbound_shipments WHERE shipment_number = '500001'")->fetchColumn()) {
                    throw new InjectedFault('Kiváltott megszakadás.');
                }
            };
        };
        $break();
        for ($run = 1; $run <= 5; $run++) {
            $good = $w->inbox()->received(Inbox::fixture(replace: ['500001' => "60{$run}", '9001' => "70{$run}"]));
            Assert::same([1, 1], [($report = $w->inbox()->run())->processed, $report->problems]);
            Assert::same(['PROCESSING', $run], [$w->inbox()->file($bad)['status'], $w->inbox()->file($bad)['attempt_count']]);
            Assert::same('PROCESSED', $w->inbox()->file($good)['status']);
        }
        Assert::same(1, $w->inbox()->run()->failed);
        Assert::same(['-:-:PROCESSING_INTERRUPTED'], $w->inbox()->errors($bad));
        Assert::same(['FAILED', 5], [$w->inbox()->file($bad)['status'], $w->inbox()->file($bad)['attempt_count']]);
        Assert::same([$w->inbox()->file($bad)['stored_name']], $w->inbox()->stored('error'));

        $w->inbox()->services()->files->restart($w->actor('admin'), $bad);
        $w->inbox()->run();
        $w->inbox()->run();
        Assert::same('PROCESSING', $w->inbox()->file($bad)['status'], 'Az újraindított fájl nem kapott új keretet');
        $w->environment->hook->after = null;
        Assert::same(1, $w->inbox()->run()->processed);
    });

    $suite->integration('Tartós zárolási ütközés akárhány futáson át: a fájl vár, a próbálkozás nem számít', static function (World $w): void {
        $w->inbox()->example();
        $id = $w->inbox()->received(Inbox::fixture());
        $busy = static function (string $needle) use ($w): void {
            $w->environment->hook->after = static function (string $sql) use ($needle): void {
                if (str_contains($sql, $needle)) {
                    $e = new PDOException('Kiváltott zárolási időtúllépés.');
                    $e->errorInfo = ['HY000', 1205, ''];
                    throw $e;
                }
            };
        };
        // Az elfogadás, illetve már a feldolgozás kezdete ütközik.
        foreach (['INSERT INTO inbound_notices', 'started'] as $needle) {
            for ($run = 0; $run < 7; $run++) {
                $busy($needle === 'started' ? 'attempt_count + ' : $needle);
                Assert::same([1, 0], [($report = $w->inbox()->run())->waiting, $report->problems]);
                Assert::same(['RECEIVED', 0], [$w->inbox()->file($id)['status'], $w->inbox()->file($id)['attempt_count']]);
            }
        }
        $w->environment->hook->after = null;
        Assert::same([1, 0], [$w->inbox()->run()->processed, $w->count('inbound_file_errors')]);
    });

    // ---------------------------------------------------------------- Tárolóhiba

    foreach (['a processing mappa hiányzik' => 'processing', 'a fájlt tartalmazó mappa nem olvasható' => 'error'] as $name => $folder) {
        $suite->integration("Tárolóhiba ({$name}): technikai hiba, a fájl vár, öt után hibás", static function (World $w) use ($folder): void {
            $w->inbox()->example();
            $id = $w->inbox()->received(Inbox::fixture());
            $path = "{$w->inbox()->root}/storage/{$folder}";
            if ($folder === 'error') {
                rename("{$w->inbox()->root}/storage/inbound/{$w->inbox()->file()['stored_name']}", "{$path}/{$w->inbox()->file()['stored_name']}");
                chmod($path, 0);
            } else {
                rmdir($path);
            }
            $repair = static fn (): bool => $folder === 'error' ? chmod($path, 0700) : mkdir($path);
            Assert::same(1, $w->inbox()->command()[0], 'Kilépési kód');
            Assert::same(['RECEIVED', 1], [$w->inbox()->file()['status'], $w->inbox()->file()['attempt_count']]);
            Assert::same([], $w->inbox()->errors($id));
            for ($run = 2; $run <= 5; $run++) {
                Assert::true($w->inbox()->run()->problems > 0, 'A tárolóhiba nem jelent meg.');
            }
            Assert::same(['FAILED', 5], [$w->inbox()->file()['status'], $w->inbox()->file()['attempt_count']]);
            Assert::same(['-:-:PROCESSING_INTERRUPTED'], $w->inbox()->errors($id));
            $repair();
            $w->inbox()->services()->files->restart($w->actor('admin'), $id);
            Assert::same([1, 0], [($report = $w->inbox()->run())->processed, $report->problems]);
        });
    }

    // ---------------------------------------------------------------- Jogok

    $suite->integration('A letöltött fájl és a napló 0600 joggal készül, bármilyen umask mellett', static function (World $w): void {
        $w->inbox()->example();
        $mode = static fn (string $path): string => decoct(fileperms($path) & 0777);
        $old = umask(0);
        try {
            $w->inbox()->put('jo.csv', Inbox::fixture());
            $w->inbox()->put('rossz.csv', 'x');
            $partial = null;
            $w->environment->hook->after = static function (string $sql) use ($w, $mode, &$partial): void {
                if ($partial === null && str_contains($sql, 'WHERE sha256')) {
                    $partial = array_map($mode, glob("{$w->inbox()->root}/storage/inbound/*.part"));
                }
            };
            Assert::same([1, 1], [($report = $w->inbox()->run())->processed, $report->failed]);
        } finally {
            umask($old);
        }
        Assert::same(['600'], $partial);
        $files = [
            ...glob("{$w->inbox()->root}/storage/archive/*.csv"), ...glob("{$w->inbox()->root}/storage/error/*.csv"),
            ...glob("{$w->inbox()->root}/storage/logs/*.log"),
        ];
        Assert::same(['600', '600', '600'], array_map($mode, $files));
    });
};
