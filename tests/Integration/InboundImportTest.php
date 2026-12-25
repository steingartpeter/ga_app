<?php

declare(strict_types=1);

use App\Core\ProcessLock;
use App\Domain\Inbound\InboundFileStatus;
use App\Domain\Item\ItemStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ForbiddenException;
use App\Interface\Storage\StorageException;
use Tests\Support\Assert;
use Tests\Support\Inbox;
use Tests\Support\InjectedFault;
use Tests\Support\Suite;
use Tests\Support\World;

/* Kolli lista fogadása (spec-02, 3.1–3.3). Minden adat kitalált. */
return static function (Suite $suite): void {
    $noNotice = static function (World $w, string $message = 'Hibás fájlból adat maradt'): void {
        foreach (['inbound_shipments', 'inbound_notices', 'inbound_invoices', 'inbound_packages', 'inbound_lines'] as $table) {
            Assert::same(0, $w->count($table), "{$message} ({$table})");
        }
    };

    // ---------------------------------------------------------------- Avizó létrehozása

    $suite->integration('AC-39 Két szállítmány, két tulajdonos: avizók létrejönnek, készlet nem', static function (World $w): void {
        [$t1, $t2] = $w->inbox()->example();
        $path = $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments'));
        $report = $w->inbox()->run();
        Assert::same([1, 1, 0, 0], [$report->registered, $report->processed, $report->failed, $report->problems]);
        Assert::same([[$t1, '500001', 'ANNOUNCED'], [$t2, '500001', 'ANNOUNCED'], [$t1, '500002', 'ANNOUNCED']], array_map(
            array_values(...),
            $w->rows('SELECT owner_id, shipment_number, status FROM inbound_notices ORDER BY id'),
        ));
        Assert::same(2, $w->count('inbound_shipments'), 'A közös kamion egy szállítmány');
        Assert::same(['PROCESSED', 1], [$w->inbox()->file()['status'], $w->inbox()->file()['attempt_count']]);
        Assert::same([$w->inbox()->file()['stored_name']], $w->inbox()->stored('archive'));
        Assert::same([[], []], [$w->inbox()->stored('inbound'), $w->inbox()->stored('processing')]);
        Assert::true(!file_exists($path), 'A távoli fájl megmaradt.');
        Assert::same([0, 0], [$w->count('stock'), $w->count('stock_movements')]);
    });

    $suite->integration('AC-39 Az egyik szállítmány hibája mindkettőt megállítja', static function (World $w) use ($noNotice): void {
        $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments', ['demo200' => 'NINCS']));
        $report = $w->inbox()->run();
        Assert::same([0, 1, 0], [$report->processed, $report->failed, $report->problems]);
        $noNotice($w);
        Assert::same(['6:item_number:ITEM_UNKNOWN'], $w->inbox()->errors());
        Assert::same([$w->inbox()->file()['stored_name']], $w->inbox()->stored('error'));
    });

    $suite->integration('AC-45, AC-52 Kisbetűs cikkszám a meglévő cikkhez kötődik; azonos cikk két beszerzési tétele két tétel', static function (World $w): void {
        [, , $item] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture(replace: ['DEMO100' => 'demo100']));
        $w->inbox()->run();
        Assert::same(
            [[$item, '4500000001', '000010', 4, '620.00', 'EUR'], [$item, '4500000002', '000020', 3, '465.50', 'EUR']],
            array_map(array_values(...), $w->rows(
                'SELECT item_id, purchase_order_number, purchase_order_line, expected_quantity, value_amount, value_currency
                 FROM inbound_lines ORDER BY id',
            )),
        );
    });

    // ---------------------------------------------------------------- Letöltés

    $suite->integration('AC-40 Átnevezésre váró fájlhoz és almappához a letöltő nem nyúl', static function (World $w): void {
        $w->inbox()->example();
        $paths = [
            $w->inbox()->put('minta.csv.tmp', Inbox::fixture()),
            $w->inbox()->put('.minta.csv', Inbox::fixture()),
        ];
        $report = $w->inbox()->run();
        Assert::same([0, 0], [$report->registered, $report->problems]);
        foreach ($paths as $path) {
            Assert::same(Inbox::fixture(), file_get_contents($path));
        }
        Assert::same(0, $w->count('inbound_files'));
        rename($paths[0], $w->inbox()->remote('minta.csv'));
        Assert::same(1, $w->inbox()->run()->processed);
    });

    $suite->integration('AC-40 Stabil méret: növekvő fájl vár, két egyező futás után kerül be', static function (World $w): void {
        $w->inbox()->example();
        $w->sql("UPDATE interface_channels SET completeness = 'STABLE_SIZE'");
        $content = Inbox::fixture();
        $path = $w->inbox()->put('minta.csv', substr($content, 0, 80));
        touch($path, time() - 100);
        Assert::same(0, $w->inbox()->run()->registered);
        file_put_contents($path, $content);
        touch($path, time() - 50);
        Assert::same(0, $w->inbox()->run()->registered, 'A megváltozott fájl bekerült');
        Assert::same($content, file_get_contents($path));
        Assert::same(1, $w->inbox()->run()->processed);
        Assert::same(0, $w->count('interface_remote_files'));
        // Azonos név, a korábbi mérettel: újra két futás kell.
        $w->inbox()->put('minta.csv', $content);
        Assert::same(0, $w->inbox()->run()->duplicates);
        Assert::same(1, $w->inbox()->run()->duplicates);
    });

    $suite->integration('Letöltés után a távoli fájl az archív mappába is kerülhet', static function (World $w): void {
        $w->inbox()->example();
        mkdir($w->inbox()->remote('kesz'));
        $w->sql("UPDATE interface_channels SET after_download = 'ARCHIVE', remote_archive_directory = 'minta/kesz'");
        $path = $w->inbox()->put('minta.csv', Inbox::fixture());
        Assert::same([1, 0], [($report = $w->inbox()->run())->processed, $report->problems]);
        Assert::true(!file_exists($path), 'A fájl az eredeti helyén maradt.');
        Assert::same(1, count(glob($w->inbox()->remote('kesz/*_minta.csv'))));
    });

    $suite->integration('Útvonal-kijátszás: hivatkozás és hibás név nem töltődik le, a többi fájl feldolgozódik', static function (World $w): void {
        $w->inbox()->example();
        $outside = "{$w->inbox()->root}/kivul.csv";
        file_put_contents($outside, Inbox::fixture());
        symlink($outside, $w->inbox()->remote('link.csv'));
        $w->inbox()->put("a\nb.csv", 'x');
        $w->inbox()->put('a\\b.csv', 'x');
        mkdir($w->inbox()->remote('mappa.csv'));
        $w->inbox()->put('minta.csv', Inbox::fixture());
        $report = $w->inbox()->run();
        Assert::same([1, 1, 4], [$report->registered, $report->processed, $report->problems]);
        Assert::same(Inbox::fixture(), file_get_contents($outside));
        Assert::true(is_link($w->inbox()->remote('link.csv')), 'A hivatkozás eltűnt.');
        Assert::true(preg_match('/\A\d{8}T\d{6}-[0-9a-f]{16}\.csv\z/', $w->inbox()->file()['stored_name']) === 1, 'Nem generált név.');
        Assert::same(substr_count($w->inbox()->log(), "\n"), count(array_filter(
            explode("\n", $w->inbox()->log()),
            json_validate(...),
        )), 'A távoli név naplósort hamisított');
    });

    $suite->integration('Egy csatorna hibája a többit nem állítja meg; inaktív csatorna nem fut', static function (World $w): void {
        [$t1] = $w->inbox()->example();
        $w->sql("UPDATE interface_channels SET directory = '../storage' WHERE code = 'minta'");
        $w->inbox()->channel('masik', [$t1 => ['10001', null]]);
        $w->inbox()->channel('titok-nelkul', [], [
            'transport' => 'SFTP', 'host' => '127.0.0.1', 'port' => 1, 'username' => 'u', 'secret_key' => 'nincs',
            'host_key_fingerprint' => 'SHA256:' . str_repeat('A', 43),
        ]);
        $w->inbox()->channel('kikapcsolt', [], ['is_active' => 0]);
        $w->inbox()->put('a.csv', Inbox::fixture(), 'masik');
        $idle = $w->inbox()->put('b.csv', 'x', 'kikapcsolt');
        $report = $w->inbox()->run();
        Assert::same([1, 2], [$report->processed, $report->problems]);
        Assert::true(file_exists($idle), 'Az inaktív csatorna fájlja eltűnt.');
        Assert::contains('"channel":"minta"', $w->inbox()->log());
    });

    $suite->integration('A túl nagy fájl látható hibát kap, a letöltési korlátnál nagyobb le sem töltődik', static function (World $w): void {
        $w->inbox()->example();
        $w->inbox()->put('nagy.csv', str_repeat('x', 5 * 1024 * 1024 + 1));
        Assert::same(1, $w->inbox()->run()->failed);
        Assert::same(['-:-:FILE_TOO_LARGE'], $w->inbox()->errors());
        $path = $w->inbox()->put('oriasi.csv', str_repeat('x', 20 * 1024 * 1024 + 1));
        Assert::same([0, 1], [($report = $w->inbox()->run())->registered, $report->problems]);
        Assert::true(file_exists($path), 'A le nem töltött fájl eltűnt.');
        Assert::same([], $w->inbox()->stored('inbound'), 'Félkész letöltés maradt');
    });

    // ---------------------------------------------------------------- Duplikáció

    $suite->integration('AC-41 Feldolgozott tartalom más néven: nincs új rekord és avizó, a beérkezés naplózva', static function (World $w): void {
        $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture());
        $w->inbox()->run();
        $file = $w->inbox()->file();
        $path = $w->inbox()->put('masik.csv', Inbox::fixture());
        $report = $w->inbox()->run();
        Assert::same([1, 0, 0], [$report->duplicates, $report->processed, $report->problems]);
        Assert::same($file, $w->inbox()->file());
        Assert::same([1, 1], [$w->count('inbound_files'), $w->count('inbound_notices')]);
        Assert::true(!file_exists($path), 'Az ismételt fájl a távoli mappában maradt.');
        $audit = $w->rows("SELECT user_id, owner_id, entity_id FROM audit_log WHERE action = 'inbound_file.duplicate'");
        Assert::same([['user_id' => null, 'owner_id' => null, 'entity_id' => $file['id']]], $audit);
        Assert::same([], $w->inbox()->stored('inbound'));
    });

    $suite->integration('Hibás tartalom újraküldve: az eredeti rekord indul újra, az új csatornán', static function (World $w): void {
        [$t1] = $w->inbox()->example();
        $right = $w->inbox()->channel('helyes', [$t1 => ['99999', null]]);
        $content = Inbox::fixture(replace: ['10001;' => '99999;']);
        $w->inbox()->put('minta.csv', $content);
        $w->inbox()->run();
        $file = $w->inbox()->file();
        Assert::same('FAILED', $file['status']);
        // A helyi példány elvesztése sem akadály: az újraküldött tartalom pótolja.
        unlink("{$w->inbox()->root}/storage/error/{$file['stored_name']}");
        $w->inbox()->put('ujra.csv', $content, 'helyes');
        Assert::same(1, $w->inbox()->run()->processed);
        $after = $w->inbox()->file();
        Assert::same(
            [$file['id'], 'PROCESSED', 2, $right, 'ujra.csv'],
            [$after['id'], $after['status'], $after['attempt_count'], $after['channel_id'], $after['original_name']],
        );
        Assert::same([1, 1], [$w->count('inbound_files'), $w->count('audit_log', "action = 'inbound_file.resubmit'")]);
        Assert::same(['1:supplier_code:OWNER_MISMATCH'], $w->inbox()->errors(), 'Az előző próbálkozás hibái');
    });

    $suite->integration('Várakozó fájl tartalma újra: nincs teendő, egyszer dolgozódik fel', static function (World $w): void {
        $w->inbox()->example();
        $w->inbox()->received(Inbox::fixture());
        $w->inbox()->put('minta.csv', Inbox::fixture());
        $report = $w->inbox()->run();
        Assert::same([1, 1, 0], [$report->duplicates, $report->processed, $report->problems]);
        Assert::same([1, 1], [$w->count('inbound_files'), $w->count('inbound_notices')]);
    });

    foreach (['ANNOUNCED', 'CLOSED', 'CANCELLED'] as $status) {
        $suite->integration("AC-48 Ismételt számla és szállítmány {$status} avizó mellett: hibás fájl, a meglévő változatlan", static function (World $w) use ($status): void {
            $w->inbox()->example();
            $w->inbox()->put('a.csv', Inbox::fixture());
            $w->inbox()->run();
            if ($status !== 'ANNOUNCED') {
                $w->sql(
                    "UPDATE inbound_notices SET status = ?, closed_by = ?, closed_at = UTC_TIMESTAMP(3), closing_note = 'Próba'",
                    [$status, $w->userId()],
                );
            }
            $before = $w->rows('SELECT n.*, l.id AS line_id, l.expected_quantity FROM inbound_notices n JOIN inbound_lines l ORDER BY l.id');
            foreach (['1:invoice_number:INVOICE_DUPLICATE' => ['500001' => '500009'], '1:shipment_number:SHIPMENT_DUPLICATE' => ['9001' => '9009']] as $error => $replace) {
                $w->inbox()->put('b.csv', Inbox::fixture(replace: $replace));
                Assert::same(1, $w->inbox()->run()->failed);
                Assert::same([$error], $w->inbox()->errors());
            }
            Assert::same($before, $w->rows('SELECT n.*, l.id AS line_id, l.expected_quantity FROM inbound_notices n JOIN inbound_lines l ORDER BY l.id'));
        });
    }

    // ---------------------------------------------------------------- Hibás tartalom

    $suite->integration('AC-42 Ismeretlen cikkszám és hibás mennyiség együtt, sorral, mezővel és tulajdonossal', static function (World $w) use ($noNotice): void {
        [$t1] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture(replace: ['DEMO100;MINTA LÖKHÁRÍTÓ;4' => 'NINCS;MINTA LÖKHÁRÍTÓ;4', ';3;465' => ';10,5;465']));
        $w->inbox()->run();
        $noNotice($w);
        Assert::same('FAILED', $w->inbox()->file()['status']);
        Assert::same(['2:item_number:ITEM_UNKNOWN', '3:quantity:FIELD_INVALID'], $w->inbox()->errors());
        Assert::same([[$t1, 'NINCS', 1], [$t1, '10,5', 1]], array_map(
            array_values(...),
            $w->rows('SELECT owner_id, received_value, attempt FROM inbound_file_errors ORDER BY id'),
        ));
        Assert::contains('MINTA LÖKHÁRÍTÓ', $w->column('SELECT message FROM inbound_file_errors ORDER BY id')[0]);
    });

    $suite->integration('AC-44 Nem engedélyezett tulajdonos a teljes fájlt megállítja; a hibája tulajdonos nélküli', static function (World $w) use ($noNotice): void {
        $w->inbox()->example();
        $w->item($w->owner('T3'), 'DEMO100');
        $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments', ['10002;' => '10003;']));
        $w->inbox()->run();
        $noNotice($w);
        Assert::same(['3:supplier_code:OWNER_MISMATCH'], $w->inbox()->errors());
        Assert::same([null], $w->column('SELECT owner_id FROM inbound_file_errors'));
    });

    $suite->integration('Eltérő vevőazonosító a fejlécben és a tételben; beállítás nélkül nem ellenőrzött', static function (World $w): void {
        $w->inbox()->example();
        $w->inbox()->put('minta.csv', $content = Inbox::fixture(replace: [';20001;' => ';20009;', "\r\n20001;9001;DEMO100;MINTA LÖKHÁRÍTÓ;3" => "\r\n20008;9001;DEMO100;MINTA LÖKHÁRÍTÓ;3"]));
        $w->inbox()->run();
        Assert::same(['1:customer_number:CUSTOMER_MISMATCH', '3:customer_number:CUSTOMER_MISMATCH'], $w->inbox()->errors());
        $w->sql('UPDATE interface_channel_owners SET customer_number = NULL');
        $w->inbox()->put('minta.csv', $content);
        Assert::same(1, $w->inbox()->run()->processed);
    });

    $suite->integration('AC-51 Kifutó vagy kivezetett cikkre és inaktív tulajdonosra nem jön létre avizó', static function (World $w) use ($noNotice): void {
        [$t1, , $item] = $w->inbox()->example();
        foreach (['PHASING_OUT', 'DISCONTINUED'] as $index => $status) {
            $w->setItemStatus($item, $status);
            $w->inbox()->put('minta.csv', Inbox::fixture(replace: ['500001' => "51000{$index}"]));
            $w->inbox()->run();
            Assert::same(['2:item_number:ITEM_NOT_ACTIVE', '3:item_number:ITEM_NOT_ACTIVE'], $w->inbox()->errors());
        }
        $w->setItemStatus($item, 'ACTIVE');
        $w->sql("UPDATE owners SET status = 'INACTIVE' WHERE id = ?", [$t1]);
        $w->inbox()->put('minta.csv', Inbox::fixture());
        $w->inbox()->run();
        Assert::same(['1:supplier_code:OWNER_INACTIVE'], $w->inbox()->errors());
        $noNotice($w);
    });

    // ---------------------------------------------------------------- Újraindítás és elvetés

    $suite->integration('AC-43 A cikk létrehozása és az újraindítás után létrejön az avizó, a régi hibák megmaradnak', static function (World $w): void {
        [$t1] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture(replace: ['DEMO100' => 'UJ-1']));
        $w->inbox()->run();
        $id = $w->inbox()->file()['id'];
        $w->item($t1, 'UJ-1');
        $admin = $w->actor('admin');
        $w->inbox()->services()->files->restart($admin, $id);
        Assert::same(1, $w->inbox()->run()->processed);
        Assert::same(['PROCESSED', 2], [$w->inbox()->file()['status'], $w->inbox()->file()['attempt_count']]);
        Assert::same(['2:item_number:ITEM_UNKNOWN', '3:item_number:ITEM_UNKNOWN'], $w->inbox()->errors());
        Assert::same([$admin->userId], $w->column("SELECT user_id FROM audit_log WHERE action = 'inbound_file.restart'"));
        Assert::same([$w->inbox()->file()['stored_name']], $w->inbox()->stored('archive'));
    });

    $suite->integration('AC-47 Hibás fájlt csak interface.manage joggal lehet újraindítani vagy elvetni', static function (World $w): void {
        $w->inbox()->example();
        $id = $w->inbox()->received('x');
        $w->inbox()->run();
        $files = $w->inbox()->services()->files;
        $before = $w->snapshot();
        foreach (['warehouse_worker', 'warehouse_manager', 'trouble_shooter', 'purchaser', 'owner_user', 'auditor'] as $role) {
            Assert::throws(ForbiddenException::class, static fn () => $files->restart($w->actor($role), $id));
            Assert::throws(ForbiddenException::class, static fn () => $files->reject($w->actor($role), $id, 'Próba'));
        }
        foreach (['inbound_files', 'audit_log'] as $table) {
            Assert::same($before[$table], $w->snapshot()[$table]);
        }
    });

    $suite->integration('Elvetés indokkal; csak hibás fájl kezelhető; az elvetettet az újraküldés indítja újra', static function (World $w): void {
        $w->inbox()->example();
        $content = Inbox::fixture(replace: ['DEMO100' => 'NINCS']);
        $w->inbox()->put('minta.csv', $content);
        $w->inbox()->run();
        $id = $w->inbox()->file()['id'];
        [$admin, $files] = [$w->actor('admin'), $w->inbox()->services()->files];
        Assert::fails(ErrorCode::InvalidInput, static fn () => $files->reject($admin, $id, ' '));
        Assert::fails(ErrorCode::FileNotFound, static fn () => $files->restart($admin, $id + 1));
        $files->reject($admin, $id, 'Téves küldés');
        Assert::same(
            ['REJECTED', $admin->userId, 'Téves küldés'],
            [$w->inbox()->file()['status'], $w->inbox()->file()['rejected_by'], $w->inbox()->file()['rejection_reason']],
        );
        Assert::fails(ErrorCode::FileStatusNotAllowed, static fn () => $files->restart($admin, $id));
        Assert::fails(ErrorCode::FileStatusNotAllowed, static fn () => $files->reject($admin, $id, 'Újra'));
        Assert::same(0, $w->inbox()->run()->failed, 'Az elvetett fájl feldolgozásra került');
        $w->inbox()->put('minta.csv', $content);
        Assert::same(1, $w->inbox()->run()->failed);
        Assert::same(['FAILED', 2, null], [$w->inbox()->file()['status'], $w->inbox()->file()['attempt_count'], $w->inbox()->file()['rejected_by']]);
    });

    // ---------------------------------------------------------------- Megszakadás

    $suite->integration('AC-46 Megszakadás a véglegesítés után, az áthelyezés előtt: csak az áthelyezés pótlódik', static function (World $w): void {
        $w->inbox()->example();
        $id = $w->inbox()->received(Inbox::fixture());
        $archive = "{$w->inbox()->root}/storage/archive";
        rmdir($archive);
        Assert::throws(StorageException::class, static fn () => $w->inbox()->services()->processor->process($id));
        Assert::same(['PROCESSED', 1], [$w->inbox()->file()['status'], count($w->inbox()->stored('processing'))]);
        mkdir($archive);
        Assert::same([0, 0], [($report = $w->inbox()->run())->processed, $report->problems]);
        Assert::same([$w->inbox()->file()['stored_name']], $w->inbox()->stored('archive'));
        Assert::same([1, 1], [$w->count('inbound_notices'), $w->inbox()->file()['attempt_count']]);
    });

    $suite->integration('Kilőtt folyamat: részleges avizó nem marad, a következő futás elölről feldolgozza', static function (World $w) use ($noNotice): void {
        $w->inbox()->example();
        $id = $w->inbox()->received(Inbox::fixture());
        $worker = $w->worker($w->inbox()->call($id), 'INSERT INTO inbound_lines');
        $worker->go();
        $worker->waitUntilPaused();
        $worker->stop();
        $noNotice($w);
        Assert::same(['PROCESSING', 1], [$w->inbox()->file()['status'], count($w->inbox()->stored('processing'))]);
        Assert::same(1, $w->inbox()->run()->processed);
        Assert::same([1, 2, 2], [$w->count('inbound_notices'), $w->count('inbound_lines'), $w->inbox()->file()['attempt_count']]);
    });

    foreach (['hibátlan' => [], 'hibás' => ['DEMO100' => 'NINCS']] as $kind => $replace) {
        $suite->integration("A feldolgozás bármely utasítása után megszakadhat: {$kind} fájl", static function (World $w) use ($replace): void {
            $w->inbox()->example();
            for ($point = 1; ; $point++) {
                $content = Inbox::fixture(replace: $replace + ['500001' => (string) (600000 + $point), '9001' => (string) (7000 + $point)]);
                $id = $w->inbox()->received($content);
                $services = $w->inbox()->services();
                $count = 0;
                $w->environment->hook->after = static function () use (&$count, $point): void {
                    if (++$count === $point) {
                        throw new InjectedFault('Kiváltott megszakadás.');
                    }
                };
                try {
                    $services->processor->process($id);
                    $interrupted = false;
                } catch (InjectedFault) {
                    $interrupted = true;
                }
                $w->environment->hook->after = null;
                $status = $w->inbox()->file($id)['status'];
                Assert::true(in_array($status, $interrupted ? ['RECEIVED', 'PROCESSING'] : ['PROCESSED', 'FAILED'], true), "{$point}. utasítás: {$status}");
                if (!$interrupted) {
                    break;
                }
                Assert::same(0, $w->inbox()->run()->problems);
                Assert::same($replace === [] ? 'PROCESSED' : 'FAILED', $w->inbox()->file($id)['status']);
            }
            Assert::true($point > 8, 'Túl kevés megszakítási pont.');
            Assert::same($replace === [] ? $point : 0, $w->count('inbound_notices'));
            Assert::same([[], []], [$w->inbox()->stored('inbound'), $w->inbox()->stored('processing')]);
            Assert::same($point, count($w->inbox()->stored($replace === [] ? 'archive' : 'error')));
        });
    }

    $suite->integration('A nyilvántartásba vétel előtti megszakadás: a távoli fájl megmarad, és újra letöltődik', static function (World $w): void {
        $w->inbox()->example();
        $path = $w->inbox()->put('minta.csv', Inbox::fixture());
        $w->environment->hook->after = static function (string $sql): void {
            if (str_contains($sql, 'INSERT INTO inbound_files')) {
                throw new InjectedFault('Kiváltott megszakadás.');
            }
        };
        Assert::same(1, $w->inbox()->run()->problems);
        $w->environment->hook->after = null;
        Assert::same([0, true], [$w->count('inbound_files'), file_exists($path)]);
        file_put_contents("{$w->inbox()->root}/storage/inbound/20300115T000000-0123456789abcdef.csv.part", 'félkész');
        // Az előző futás gazdátlan helyi példánya az error mappába kerül, és technikai hibaként jelenik meg.
        Assert::same([1, 1], [($report = $w->inbox()->run())->processed, $report->problems]);
        Assert::same([[], 1], [$w->inbox()->stored('inbound'), count($w->inbox()->stored('error'))]);
    });

    $suite->integration('Hiányzó vagy megváltozott helyi fájl: FILE_UNAVAILABLE, avizó nélkül', static function (World $w) use ($noNotice): void {
        $w->inbox()->example();
        $id = $w->inbox()->received(Inbox::fixture());
        file_put_contents("{$w->inbox()->root}/storage/inbound/{$w->inbox()->file($id)['stored_name']}", 'más');
        $missing = $w->inbox()->received(Inbox::fixture(replace: ['500001' => '500009']));
        unlink("{$w->inbox()->root}/storage/inbound/{$w->inbox()->file($missing)['stored_name']}");
        Assert::same([2, 0], [($report = $w->inbox()->run())->failed, $report->problems]);
        foreach ([$id, $missing] as $file) {
            Assert::same(['-:-:FILE_UNAVAILABLE'], $w->inbox()->errors($file));
        }
        $noNotice($w);
    });

    $suite->integration('Tartós zárolási ütközés: a fájl hiba nélkül vár a következő futásra', static function (World $w): void {
        $w->inbox()->example();
        $id = $w->inbox()->received(Inbox::fixture());
        $attempts = 0;
        $w->environment->hook->after = static function (string $sql) use (&$attempts): void {
            if (str_contains($sql, 'INSERT INTO inbound_notices')) {
                $attempts++;
                $e = new PDOException('Kiváltott zárolási időtúllépés.');
                $e->errorInfo = ['HY000', 1205, ''];
                throw $e;
            }
        };
        Assert::same(InboundFileStatus::Received, $w->inbox()->services()->processor->process($id));
        $w->environment->hook->after = null;
        Assert::same([3, 'RECEIVED', 0], [$attempts, $w->inbox()->file()['status'], $w->count('inbound_file_errors')]);
        Assert::same(1, $w->inbox()->run()->processed);
    });

    // ---------------------------------------------------------------- Párhuzamos futás

    foreach ([
        'számla, közös cikk' => [['500001' => '500009'], 'INVOICE_DUPLICATE'],
        'számla, eltérő cikk' => [['500001' => '500009', 'DEMO100' => 'DEMO200'], 'INVOICE_DUPLICATE'],
        'szállítmány, eltérő cikk' => [['9001' => '9009', 'DEMO100' => 'DEMO200'], 'SHIPMENT_DUPLICATE'],
    ] as $name => [$replace, $code]) {
        $suite->integration("AC-50 Két egyszerre feldolgozott fájl, azonos {$name}: pontosan egy avizó", static function (World $w) use ($replace, $code): void {
            $w->inbox()->example();
            $first = $w->inbox()->received(Inbox::fixture());
            $second = $w->inbox()->received(Inbox::fixture(replace: $replace));
            $outcomes = $w->race($w->inbox()->call($first), $w->inbox()->call($second));
            Assert::same([null, null], [$outcomes[0]->error, $outcomes[1]->error]);
            Assert::same(['PROCESSED', 'FAILED'], [$outcomes[0]->result, $outcomes[1]->result]);
            Assert::true(str_ends_with($w->inbox()->errors($second)[0], $code), implode(', ', $w->inbox()->errors($second)));
            // Eltérő cikkeknél nincs közös zár: az ütközést az egyedi kulcs jelzi.
            Assert::same(isset($replace['DEMO100']) ? [1062] : [], $outcomes[1]->databaseErrors);
            Assert::same([1, 1, 1], [$w->count('inbound_shipments'), $w->count('inbound_notices'), $w->count('inbound_invoices')]);
        });
    }

    $suite->integration('AC-50 Ha az első fájl visszagördül, a második sikerül', static function (World $w): void {
        $w->inbox()->example();
        $first = $w->inbox()->received(Inbox::fixture());
        $second = $w->inbox()->received(Inbox::fixture(replace: ['500001' => '500009']));
        [, $follower] = $w->race($w->inbox()->call($first), $w->inbox()->call($second), firstFails: true);
        Assert::same('PROCESSED', $follower->result);
        Assert::same(['500009'], $w->column('SELECT shipment_number FROM inbound_notices'));
    });

    $suite->integration('AC-53 Nyitott avizó mellett a cikk nem vezethető ki, a válasz megnevezi a szállítmányt', static function (World $w): void {
        [, , $item] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture());
        $w->inbox()->run();
        $w->do('admin', 'changeStatus', $item, ItemStatus::PhasingOut);
        $e = $w->refused(ErrorCode::ItemNotClosable, $w->call('admin', 'changeStatus', $item, ItemStatus::Discontinued));
        Assert::same(['INBOUND_NOTICE'], $e->details['obstacles']);
        Assert::contains('500001', $e->getMessage());
        $w->sql(
            "UPDATE inbound_notices SET status = 'CLOSED', closed_by = ?, closed_at = UTC_TIMESTAMP(3)",
            [$w->userId()],
        );
        $w->do('admin', 'changeStatus', $item, ItemStatus::Discontinued);
    });

    $suite->integration('AC-54, AC-53 Előbb a befogadás: az avizó érvényes, a kifutás megvárja, a kivezetés elutasítva', static function (World $w): void {
        [, , $item] = $w->inbox()->example();
        $id = $w->inbox()->received(Inbox::fixture());
        [$import, $change] = $w->race(
            $w->inbox()->call($id),
            $w->call('admin', 'changeStatus', $item, ItemStatus::PhasingOut),
        );
        Assert::same(['PROCESSED', null], [$import->result, $change->error]);
        Assert::same(1, $w->count('inbound_notices'));
        $w->refused(ErrorCode::ItemNotClosable, $w->call('admin', 'changeStatus', $item, ItemStatus::Discontinued));
    });

    foreach ([['ACTIVE', ItemStatus::PhasingOut, 'AC-54 Előbb a kifutás'], ['PHASING_OUT', ItemStatus::Discontinued, 'AC-53, AC-54 Előbb a kivezetés']] as [$from, $to, $name]) {
        $suite->integration("{$name}: a fájl ITEM_NOT_ACTIVE, avizó nem marad", static function (World $w) use ($from, $to, $noNotice): void {
            [, , $item] = $w->inbox()->example();
            $w->setItemStatus($item, $from);
            $id = $w->inbox()->received(Inbox::fixture());
            [$change, $import] = $w->race($w->call('admin', 'changeStatus', $item, $to), $w->inbox()->call($id));
            Assert::same([null, 'FAILED'], [$change->error, $import->result]);
            Assert::same('2:item_number:ITEM_NOT_ACTIVE', $w->inbox()->errors($id)[0]);
            $noNotice($w);
        });
    }

    // ---------------------------------------------------------------- bin/import.php

    $suite->integration('bin/import.php: feldolgozás, kilépési kódok, párhuzamos futás kizárása', static function (World $w): void {
        $w->inbox()->example();
        $run = static fn (string ...$arguments): array => $w->inbox()->command([], ...$arguments);
        $w->inbox()->put('minta.csv', Inbox::fixture());
        [$code, $output] = $run();
        Assert::same(0, $code, $output);
        Assert::contains('feldolgozva: 1', $output);
        Assert::same(2, $run('felesleges')[0]);

        $lock = new ProcessLock($w->environment->control);
        Assert::true($lock->acquire('inbound-import'), 'A zár nem szerezhető meg.');
        try {
            $path = $w->inbox()->put('b.csv', 'hibás tartalom');
            Assert::same(3, $run()[0]);
            Assert::true(file_exists($path), 'A kizárt futás fájlhoz nyúlt.');
        } finally {
            $lock->release('inbound-import');
        }
        Assert::same(0, $run()[0], 'A tartalmilag hibás fájl nem technikai hiba');
        Assert::same('FAILED', $w->inbox()->file()['status']);
        $w->sql("UPDATE interface_channels SET directory = 'nincs'");
        Assert::same(1, $run()[0]);
    });
};
