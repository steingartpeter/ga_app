<?php

declare(strict_types=1);

use App\Domain\Inbound\ManualPackage;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Call;
use Tests\Support\Suite;
use Tests\Support\World;

return static function (Suite $suite): void {
    $suite->integration('AC-11, AC-138 20 darab betárolva, 40-re jelzés: a jelzés nem változtat készletet, és a kollihoz kötődik', static function (World $w): void {
        [, $item] = $w->example();
        $w->run($w->unpackCall(20));
        $before = $w->snapshot();
        $report = $w->do('warehouse_worker', 'reportNoFit', $w->openPackage, 'P-1', 40)->reportId;
        $after = $w->snapshot();
        foreach (['stock', 'stock_operations', 'stock_movements', 'location_assignments', 'locations', 'inbound_lines'] as $table) {
            Assert::same($before[$table], $after[$table], "Megváltozott: {$table}");
        }
        Assert::same([[60, 30], 'OPEN'], [$w->stock($item, 'A'), $w->reportStatus($report)]);
        Assert::same([[$w->openPackage, 40]], array_map(array_values(...), $w->rows('SELECT package_id, quantity FROM no_fit_reports')));
    });

    // Minden blokkolt művelethez olyan állapot kell, amelyben a jelzés nélkül sikerülne.
    $available = StockStatus::Available;
    $damaged = StockStatus::Damaged;
    $startBlock = static fn (World $w, int $n): Call => $w->call('trouble_shooter', 'startBlock', 'A', 'P-1', $available, $n, 'Z', $damaged);
    $blocked = static function (World $w) use ($startBlock): void {
        $w->do('warehouse_worker', 'confirmBlock', $w->run($startBlock($w, 5))->taskId, 'Z');
    };
    $cases = [
        'betárolás a kolliból' => static fn (World $w): Call => $w->unpackCall(5),
        'áthelyezés indítása' => static fn (World $w): Call => $w->call(
            'warehouse_manager', 'startTransfer', $w->column('SELECT id FROM items')[0], 'B',
        ),
        'zárolás indítása' => static fn (World $w): Call => $startBlock($w, 5),
        'megkezdett zárolás igazolása' => static fn (World $w): Call => $w->call(
            'warehouse_worker', 'confirmBlock', $w->run($startBlock($w, 5))->taskId, 'Z',
        ),
        'feloldás indítása' => static function (World $w) use ($blocked, $damaged): Call {
            $blocked($w);

            return $w->call('trouble_shooter', 'startUnblock', 'Z', 'P-1', $damaged, 5);
        },
        'megkezdett feloldás igazolása' => static function (World $w) use ($blocked, $damaged): Call {
            $blocked($w);
            $task = $w->do('trouble_shooter', 'startUnblock', 'Z', 'P-1', $damaged, 5)->taskId;

            return $w->call('warehouse_worker', 'confirmUnblock', $task, 'A');
        },
        'selejtezés' => static function (World $w) use ($blocked, $damaged): Call {
            $blocked($w);

            return $w->call('warehouse_manager', 'scrap', 'Z', 'P-1', $damaged, 5, 'Eltört');
        },
        'második jelzés' => static fn (World $w): Call => $w->call(
            'warehouse_worker', 'reportNoFit', $w->openPackage, 'P-1', 1,
        ),
    ];
    foreach ($cases as $name => $prepare) {
        $suite->integration("AC-11 Nyitott jelzés blokkolja, a lezárása feloldja: {$name}", static function (World $w) use ($prepare): void {
            $w->example();
            $call = $prepare($w);
            $report = $w->reportNoFit();
            $w->refused(ErrorCode::ItemHasNoFitReport, $call);
            $w->do('warehouse_worker', 'cancelNoFitReport', $report);
            $w->run($call);
        });
    }

    $suite->integration('AC-11 Nyitott jelzés blokkolja, a lezárása feloldja: új cikk helyen maradt áru betárolása és zárolása', static function (World $w) use ($available, $damaged): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('A');
        $w->location('Z', 'BLOCKED');
        $w->atNewPart($owner, $item, 'N1', 5);
        $w->atNewPart($owner, $item, 'N2', 5);
        $w->run($w->assignCall('N1', 'P-1', 'A'));
        $report = $w->do('warehouse_worker', 'reportNoFit', $w->package($owner, [[$item, 9]]), 'P-1', 9)->reportId;
        $calls = [
            $w->call('warehouse_worker', 'putAway', 'N2', 'P-1', 3, 'A'),
            $w->call('trouble_shooter', 'startBlock', 'N2', 'P-1', $available, 2, 'Z', $damaged),
        ];
        foreach ($calls as $call) {
            $w->refused(ErrorCode::ItemHasNoFitReport, $call);
        }
        $w->do('warehouse_worker', 'cancelNoFitReport', $report);
        array_map($w->run(...), $calls);
    });

    $suite->integration('AC-138 Nyitott jelzés mellett más kolliból sem tárolható be ép darab, a sérült és a kolli többi cikke igen', static function (World $w) use ($damaged): void {
        [$owner, $item] = $w->example();
        $second = $w->item($owner, 'P-2');
        $w->location('N', 'NEW_PART');
        $mixed = $w->package($owner, [[$item, 60], [$second, 4]]);
        $w->reportNoFit(20);
        $receive = static fn (string $number, string $target, StockStatus $status = StockStatus::Available): Call
            => $w->call('warehouse_worker', 'receive', $mixed, $number, $target, 4, $status);
        $w->refused(ErrorCode::ItemHasNoFitReport, $receive('P-1', 'A'));
        $w->run($receive('P-2', 'N'));
        $w->run($receive('P-1', 'Z', $damaged));
        Assert::same([[60, 30], [4, 0], [4, 0]], [$w->stock($item, 'A'), $w->stock($second, 'N'), $w->stock($item, 'Z', 'DAMAGED')]);
    });

    $suite->integration('Nyitott jelzés mellett az új foglalás engedett (8/8)', static function (World $w): void {
        [$owner, $item] = $w->example();
        $w->reportNoFit();
        $w->run($w->reserveCall($owner, $item, 10));
        Assert::same([40, 40], $w->stock($item, 'A'));
    });

    $suite->integration('Nyitott jelzés mellett a foglalás oldása engedett (3.3)', static function (World $w): void {
        [$owner, $item] = $w->example();
        $w->reportNoFit();
        $w->run($w->releaseCall($owner, $item, 30));
        Assert::same([40, 0], $w->stock($item, 'A'));
    });

    $suite->integration('A jelzés visszavonása könyvelés nélkül lezárja, másodszor már nem vonható vissza', static function (World $w): void {
        [, $item] = $w->example();
        $operations = $w->count('stock_operations');
        $report = $w->reportNoFit();
        $w->do('trouble_shooter', 'cancelNoFitReport', $report);
        Assert::same('CANCELLED', $w->reportStatus($report));
        Assert::same($operations, $w->count('stock_operations'));
        Assert::same([40, 30], $w->stock($item, 'A'));
        $w->refused(ErrorCode::ReportClosed, $w->call('trouble_shooter', 'cancelNoFitReport', $report));
        $w->refused(ErrorCode::ReportClosed, $w->call('trouble_shooter', 'resolveNoFit', $report, 'B'));
    });

    $suite->integration('A jelzés más cikk mozgását nem blokkolja', static function (World $w): void {
        [$owner] = $w->example();
        $w->reportNoFit();
        $other = $w->stocked($owner, 'P-2', 'C', 5);
        Assert::same([5, 0], $w->stock($other, 'C'));
    });

    $suite->integration('AC-12, AC-139 Rendezés: készletmozgás nélkül RESOLVED, B lefoglalt, áthelyezés 60 darabra', static function (World $w): void {
        [$owner, $item] = $w->example();
        $report = $w->reportNoFit(20);
        $before = $w->snapshot();
        $result = $w->do('trouble_shooter', 'resolveNoFit', $report, 'B');
        $after = $w->snapshot();
        foreach (['stock', 'stock_operations', 'stock_movements', 'location_assignments', 'locations'] as $table) {
            Assert::same($before[$table], $after[$table], "Megváltozott: {$table}");
        }
        Assert::same([null, 'RESOLVED'], [$result->operationId, $w->reportStatus($report)]);
        $task = $w->task($result->taskId);
        Assert::same(
            ['FULL', 'PENDING', 60, $report, $w->locations['A'], $w->locations['B'], null, null],
            [$task['task_type'], $task['status'], $task['quantity'], $task['no_fit_report_id'], $task['source_location_id'],
                $task['target_location_id'], $task['outstanding_location_id'], $task['outstanding_quantity']],
        );
        Assert::same(null, $w->ownerOf('B'), 'A célhely tulajdonosa az igazolásig üres');
        $w->atNewPart($owner, $w->item($owner, 'P-2'), 'N', 3);
        $w->refused(ErrorCode::LocationNotFree, $w->assignCall('N', 'P-2', 'B'));
    });

    $suite->integration('AC-26 Üres standard helynél az összerendelés azonnal átkerül, feladat nem készül, az audit_log rögzíti', static function (World $w) use ($available, $damaged): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 5);
        $w->location('B');
        $w->location('Z', 'BLOCKED');
        $block = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', $available, 5, 'Z', $damaged)->taskId;
        $w->do('warehouse_worker', 'confirmBlock', $block, 'Z');
        $package = $w->package($owner, [[$item, 9]]);
        $report = $w->do('warehouse_worker', 'reportNoFit', $package, 'P-1', 9)->reportId;
        $operations = $w->count('stock_operations');
        $call = $w->call('trouble_shooter', 'resolveNoFit', $report, 'B');
        $result = $w->run($call);
        Assert::same([null, 0, $w->locations['B']], [$result->taskId, $result->quantity, $result->locationId]);
        Assert::same(['B', null, $owner, null], [$w->assignedTo($item), $w->ownerOf('A'), $w->ownerOf('B'), $w->stock($item, 'A')]);
        Assert::same([$operations, 0, 'RESOLVED'], [
            $w->count('stock_operations'), $w->count('transfer_tasks', "task_type = 'FULL'"), $w->reportStatus($report),
        ]);
        $audit = $w->rows("SELECT request_id, old_values, new_values FROM audit_log WHERE action = 'assignment.move'");
        Assert::same([1, $call->requestId->value], [count($audit), $audit[0]['request_id']]);
        Assert::same(
            [$w->locations['A'], $w->locations['B']],
            [json_decode($audit[0]['old_values'], true)['location_id'], json_decode($audit[0]['new_values'], true)['location_id']],
        );
        // A maradék az új helyre tárolható be, a régi hely más cikké lehet.
        $w->refused(ErrorCode::WrongLocation, $w->call('warehouse_worker', 'receive', $package, 'P-1', 'A', 9));
        $w->do('warehouse_worker', 'receive', $package, 'P-1', 'B', 9);
        $w->stocked($owner, 'P-2', 'A', 1);
    });

    $suite->integration('AC-13, AC-140 Közben elfoglalt célhellyel a rendezés elutasítva, a jelzés nyitva marad', static function (World $w): void {
        [$owner] = $w->example();
        $report = $w->reportNoFit();
        $w->stocked($owner, 'P-2', 'B', 5);
        $w->refused(ErrorCode::LocationNotFree, $w->call('trouble_shooter', 'resolveNoFit', $report, 'B'));
        Assert::same('OPEN', $w->reportStatus($report));
    });

    $suite->integration('AC-14 Megkezdett szedés mellett a rendezés elutasítva, az akadály megnevezésével', static function (World $w): void {
        $w->example();
        $report = $w->reportNoFit();
        $w->modules->startedPick = true;
        $e = $w->refused(ErrorCode::PickInProgress, $w->call('trouble_shooter', 'resolveNoFit', $report, 'B'));
        Assert::contains('megkezdett szedés', $e->getMessage());
        $w->modules->startedPick = false;
        $w->do('trouble_shooter', 'resolveNoFit', $report, 'B');
    });

    $suite->integration('Folyó leltár a standard helyen megállítja a rendezést (3.3)', static function (World $w): void {
        $w->example();
        $report = $w->reportNoFit();
        $w->setLocationStatus('A', 'COUNTING');
        $w->refused(ErrorCode::LocationStatusNotAllowed, $w->call('trouble_shooter', 'resolveNoFit', $report, 'B'));
    });

    $suite->integration('AC-16, AC-158 Az átvételi zónába semelyik művelet nem könyvelhet alkatrészt, tulajdonosa sosem lesz', static function (World $w) use ($available, $damaged): void {
        [$t1] = $w->example();
        $zone = $w->zone();
        $t2 = $w->owner('T2');
        $foreign = $w->item($t2, 'P-1');
        $w->package($t2, [[$foreign, 5]]);
        $w->atNewPart($t1, $w->item($t1, 'P-2'), 'N', 5);
        foreach ([
            [ErrorCode::WrongLocation, $w->unpackCall(1, $zone)],
            [ErrorCode::LocationWrongType, $w->unpackCall(1, $zone, $damaged)],
            [ErrorCode::LocationWrongType, $w->receiveCall($t2, $foreign, $zone, 1)],
            [ErrorCode::LocationWrongType, $w->assignCall('N', 'P-2', $zone)],
            [ErrorCode::LocationWrongType, $w->call('trouble_shooter', 'startBlock', 'A', 'P-1', $available, 1, $zone, $damaged)],
            [ErrorCode::LocationWrongType, $w->call('warehouse_manager', 'startTransfer', $w->column('SELECT id FROM items ORDER BY id')[0], $zone)],
        ] as [$code, $call]) {
            $w->refused($code, $call);
        }
        Assert::same(null, $w->ownerOf($zone));
    });

    $suite->integration('AC-17, AC-141 Közben érkező foglalás is átkerül: B 60/40, a maradék csak B-re tárolható be', static function (World $w): void {
        [$owner, $item] = $w->example();
        $task = $w->resolveNoFit(20);
        $w->run($w->reserveCall($owner, $item, 10));
        $w->refused(ErrorCode::ItemInTransfer, $w->unpackCall(40));
        $w->pickUp($task);
        $w->do('warehouse_worker', 'confirmTransfer', $task, 'A', 'P-1', 'B', true);
        Assert::same([null, [60, 40]], [$w->stock($item, 'A'), $w->stock($item, 'B')]);
        Assert::same([null, $owner, 'B'], [$w->ownerOf('A'), $w->ownerOf('B'), $w->assignedTo($item)]);
        $w->refused(ErrorCode::WrongLocation, $w->unpackCall(40));
        $w->run($w->unpackCall(40, 'B'));
        Assert::same([[100, 40], [60]], [$w->stock($item, 'B'), $w->received($w->openPackage)]);
    });

    $suite->integration('AC-25 Lemondás készletmozgás nélkül: A 60/30, B szabad, a jelzés újra nyitott és rendezhető', static function (World $w): void {
        [$owner, $item] = $w->example();
        $report = $w->reportNoFit(20);
        $task = $w->do('trouble_shooter', 'resolveNoFit', $report, 'B')->taskId;
        $operations = $w->count('stock_operations');
        $w->do('trouble_shooter', 'cancelTransfer', $task);
        Assert::same([[60, 30], $operations], [$w->stock($item, 'A'), $w->count('stock_operations')]);
        Assert::same(['OPEN', 'CANCELLED'], [$w->reportStatus($report), $w->task($task)['status']]);
        $w->stocked($owner, 'P-2', 'B', 1);
        $w->do('trouble_shooter', 'resolveNoFit', $report, 'C');
    });

    $suite->integration('AC-38 Megkezdett, jelzésből indult áthelyezés csak a forráshely szkennelésével mondható le', static function (World $w): void {
        [, $item] = $w->example();
        $task = $w->resolveNoFit(20);
        $w->pickUp($task);
        foreach ([[], ['B'], [$w->zone()]] as $scanned) {
            $w->refused(ErrorCode::WrongLocation, $w->call('trouble_shooter', 'cancelTransfer', $task, ...$scanned));
        }
        $w->do('trouble_shooter', 'cancelTransfer', $task, 'A');
        Assert::same([[60, 30], 'CANCELLED', ['OPEN']], [
            $w->stock($item, 'A'), $w->task($task)['status'], $w->column('SELECT status FROM no_fit_reports'),
        ]);
    });

    $suite->integration('A lemondást az időközben megnőtt foglalás sem akadályozza (3.4)', static function (World $w): void {
        [$owner, $item] = $w->example();
        $task = $w->resolveNoFit(20);
        $w->run($w->reserveCall($owner, $item, 30));
        $w->do('trouble_shooter', 'changeTransferTarget', $task, 'C');
        Assert::same($w->locations['C'], $w->task($task)['target_location_id']);
        $w->do('trouble_shooter', 'cancelTransfer', $task);
        Assert::same([60, 60], $w->stock($item, 'A'));
    });

    $suite->integration('AC-161 Nyitott jelzés és abból indult áthelyezés alatt a kolli nem jelenthető készre és nem vonható vissza', static function (World $w): void {
        $w->example();
        $calls = [
            $w->call('warehouse_worker', 'finishPackage', $w->openPackage),
            $w->call('warehouse_worker', 'undoArrival', $w->openPackage),
        ];
        $report = $w->reportNoFit();
        $blocked = static function (?int $transfer) use ($w, $calls, $report): void {
            foreach ($calls as $call) {
                $e = $w->refused(ErrorCode::PackageHasOpenNoFit, $call);
                Assert::same(['items' => [['item_number' => 'P-1', 'report_id' => $report, 'transfer_id' => $transfer]]], $e->details);
                Assert::contains('P-1', $e->getMessage());
            }
        };
        $blocked(null);
        $task = $w->do('trouble_shooter', 'resolveNoFit', $report, 'B')->taskId;
        $blocked($task);
        $w->pickUp($task);
        $blocked($task);
        $w->do('warehouse_worker', 'confirmTransfer', $task, 'A', 'P-1', 'B', true);
        $w->run($calls[0]);
        Assert::same(['DONE'], $w->column('SELECT status FROM inbound_packages WHERE id = ?', [$w->openPackage]));
    });

    $suite->integration('Nyitott jelzés mellett a kézi avizó nem szüntethető meg', static function (World $w): void {
        [$owner] = $w->example();
        $created = $w->do('warehouse_manager', 'createManualShipment', $owner, 'KEZI', [new ManualPackage('K', ['P-1'], 'KSZ')]);
        [$package] = $created->packageIds;
        $w->arrive($created->shipmentId, 'K');
        $report = $w->do('warehouse_worker', 'reportNoFit', $package, 'P-1', 3)->reportId;
        $cancel = $w->call('warehouse_manager', 'cancelManualNotice', $w->noticeOf($package), 'Téves felvétel');
        $w->refused(ErrorCode::PackageHasOpenNoFit, $cancel);
        $w->do('warehouse_worker', 'cancelNoFitReport', $report);
        $w->run($cancel);
    });

    $suite->integration('Jelzés csak átvett, még nem kész kolli standard hellyel bíró, nem visszatartandó cikkére adható', static function (World $w): void {
        [$owner, $item] = $w->example();
        $report = static fn (int $package, string $code): Call => $w->call('warehouse_worker', 'reportNoFit', $package, $code, 5);
        $w->refused(ErrorCode::ItemNotOnNotice, $report($w->openPackage, 'NINCS'));
        $w->refused(ErrorCode::ItemHasNoLocation, $report($w->package($owner, [[$w->item($owner, 'P-2'), 5]]), 'P-2'));
        $w->refused(ErrorCode::PackageNotArrived, $report($w->package($owner, [[$item, 5]], arrived: false), 'P-1'));
        $done = $w->package($owner, [[$item, 5]]);
        $w->do('warehouse_worker', 'finishPackage', $done);
        $w->refused(ErrorCode::PackageDone, $report($done, 'P-1'));
        $w->setItemStatus($item, 'PHASING_OUT');
        $w->refused(ErrorCode::ItemStatusNotAllowed, $report($w->package($owner, [[$item, 0]]), 'P-1'));
        $w->run($report($w->openPackage, 'P-1'));
    });
};
