<?php

declare(strict_types=1);

use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Call;
use Tests\Support\Suite;
use Tests\Support\World;

return static function (Suite $suite): void {
    $suite->integration('AC-11 A „nem fér el” jelzés nem változtat készletet', static function (World $w): void {
        [, $item] = $w->example();
        $before = $w->snapshot();
        $report = $w->reportNoFit();
        $after = $w->snapshot();
        foreach (['stock', 'stock_operations', 'stock_movements', 'location_assignments', 'locations'] as $table) {
            Assert::same($before[$table], $after[$table], "Megváltozott: {$table}");
        }
        Assert::same([[40, 30], [60, 0]], [$w->stock($item, 'A'), $w->stock($item, 'R')]);
        Assert::same('OPEN', $w->reportStatus($report));
    });

    // Minden blokkolt művelethez olyan állapot kell, amelyben a jelzés nélkül sikerülne.
    $available = StockStatus::Available;
    $damaged = StockStatus::Damaged;
    $startBlock = static fn (World $w, int $n): Call => $w->call('trouble_shooter', 'startBlock', 'A', 'P-1', $available, $n, 'Z', $damaged);
    $blocked = static function (World $w) use ($startBlock): void {
        $w->do('warehouse_worker', 'confirmBlock', $w->run($startBlock($w, 5))->taskId, 'Z');
    };
    $cases = [
        'betárolás' => static fn (World $w): Call => $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 5, 'A'),
        'áthelyezés indítása' => static fn (World $w): Call => $w->call(
            'warehouse_manager', 'startTransfer', $w->column('SELECT id FROM items')[0], 'B',
        ),
        'zárolás indítása' => static fn (World $w): Call => $startBlock($w, 5),
        'zárolás indítása átvételi helyről' => static fn (World $w): Call => $w->call(
            'trouble_shooter', 'startBlock', 'R', 'P-1', $available, 5, 'Z', $damaged,
        ),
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
        'második jelzés' => static fn (World $w): Call => $w->call('warehouse_worker', 'reportNoFit', 'R', 'P-1', 1),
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

    $suite->integration('Nyitott jelzés mellett az új szállítmány átvétele engedett (8/8)', static function (World $w): void {
        [$owner, $item] = $w->example();
        $w->reportNoFit();
        $w->receive($owner, $item, 'R', 15);
        Assert::same([75, 0], $w->stock($item, 'R'));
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
        Assert::same([60, 0], $w->stock($item, 'R'));
        $w->refused(ErrorCode::ReportClosed, $w->call('trouble_shooter', 'cancelNoFitReport', $report));
        $w->refused(ErrorCode::ReportClosed, $w->call('trouble_shooter', 'resolveNoFit', $report, 'B'));
    });

    $suite->integration('A jelzés más cikk mozgását nem blokkolja', static function (World $w): void {
        [$owner] = $w->example();
        $w->reportNoFit();
        $other = $w->stocked($owner, 'P-2', 'C', 5);
        Assert::same([5, 0], $w->stock($other, 'C'));
    });

    $suite->integration('AC-12 Igazolás és indítás együtt: R 0, A 100/30, B lefoglalt, feladat 100 darabra', static function (World $w): void {
        [$owner, $item] = $w->example();
        $report = $w->reportNoFit();
        $result = $w->do('trouble_shooter', 'resolveNoFit', $report, 'B');

        Assert::same([null, [100, 30], null], [$w->stock($item, 'R'), $w->stock($item, 'A'), $w->stock($item, 'B')]);
        Assert::same('RESOLVED', $w->reportStatus($report));
        Assert::same([['R', 'AVAILABLE', -60], ['A', 'AVAILABLE', 60]], $w->movements($result->operationId));
        Assert::same('NO_FIT', $w->column('SELECT reason_code FROM stock_operations WHERE id = ?', [$result->operationId])[0]);
        $task = $w->task($result->taskId);
        Assert::same(
            ['FULL', 'PENDING', 100, 60, $w->locations['R'], $w->locations['A'], $w->locations['B']],
            [$task['task_type'], $task['status'], $task['quantity'], $task['outstanding_quantity'],
                $task['outstanding_location_id'], $task['source_location_id'], $task['target_location_id']],
        );
        Assert::same(null, $w->ownerOf('B'), 'A célhely tulajdonosa az igazolásig üres');
        $w->receive($owner, $w->item($owner, 'P-2'), 'R', 3);
        $w->refused(ErrorCode::LocationNotFree, $w->call('warehouse_worker', 'putAway', 'R', 'P-2', 3, 'B'));
    });

    $suite->integration('AC-13 Közben elfoglalt célhellyel a betárolás sem könyvelődik', static function (World $w): void {
        [$owner] = $w->example();
        $report = $w->reportNoFit();
        $w->stocked($owner, 'P-2', 'B', 5);
        $w->refused(ErrorCode::LocationNotFree, $w->call('trouble_shooter', 'resolveNoFit', $report, 'B'));
        Assert::same('OPEN', $w->reportStatus($report));
    });

    $suite->integration('AC-14 Megkezdett szedés mellett az igazolás elutasítva, az akadály megnevezésével', static function (World $w): void {
        $w->example();
        $report = $w->reportNoFit();
        $w->modules->startedPick = true;
        $e = $w->refused(ErrorCode::PickInProgress, $w->call('trouble_shooter', 'resolveNoFit', $report, 'B'));
        Assert::contains('megkezdett szedés', $e->getMessage());
        $w->modules->startedPick = false;
        $w->do('trouble_shooter', 'resolveNoFit', $report, 'B');
    });

    foreach (['A', 'R'] as $location) {
        $suite->integration("Folyó leltár a(z) {$location} helyen megállítja az igazolást (3.3)", static function (World $w) use ($location): void {
            $w->example();
            $report = $w->reportNoFit();
            $w->setLocationStatus($location, 'COUNTING');
            $w->refused(
                ErrorCode::LocationStatusNotAllowed,
                $w->call('trouble_shooter', 'resolveNoFit', $report, 'B'),
            );
        });
    }

    $suite->integration('AC-16 A kint lévő áru üresnek látszó helyére más tulajdonos csak az igazolás után vehet át', static function (World $w): void {
        [$t1, $item] = $w->example();
        $task = $w->resolveNoFit();
        Assert::same(null, $w->ownerOf('R'), 'Az R hely a rendszerben üres');
        $t2 = $w->owner('T2');
        $receive = $w->call('warehouse_worker', 'receive', $t2, $w->item($t2, 'P-1'), 'R', 4, StockStatus::Available, true);
        $e = $w->refused(ErrorCode::LocationNotUsable, $receive);
        Assert::notContains('T1', $e->getMessage() . json_encode($e->details));

        $w->pickUp($task);
        $w->do('warehouse_worker', 'confirmTransfer', $task, 'A', 'P-1', 'B', true);
        $w->run($receive);
        Assert::same($t2, $w->ownerOf('R'));
        Assert::same([100, 30], $w->stock($item, 'B'));
    });

    $suite->integration('Kint lévő áru mellé ugyanaz a tulajdonos vehet át árut (3.3)', static function (World $w): void {
        [$owner, $item] = $w->example();
        $w->resolveNoFit();
        $w->receive($owner, $item, 'R', 4);
        Assert::same([4, 0], $w->stock($item, 'R'));
        $w->refused(ErrorCode::ItemInTransfer, $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 4, 'A'));
    });

    $suite->integration('AC-17 Közben érkező foglalás is átkerül: B 100/40, A szabad', static function (World $w): void {
        [$owner, $item] = $w->example();
        $task = $w->resolveNoFit();
        $w->run($w->reserveCall($owner, $item, 10));
        $w->pickUp($task);
        $w->do('warehouse_worker', 'confirmTransfer', $task, 'A', 'P-1', 'B', true);
        Assert::same([null, [100, 40]], [$w->stock($item, 'A'), $w->stock($item, 'B')]);
        Assert::same([null, $owner], [$w->ownerOf('A'), $w->ownerOf('B')]);
        Assert::same('B', $w->assignedTo($item));
    });

    $suite->integration('AC-25 Lemondás visszakönyveléssel: A 40/30, R 60, a jelzés újra nyitott', static function (World $w): void {
        [$owner, $item] = $w->example();
        $report = $w->reportNoFit();
        $resolved = $w->do('trouble_shooter', 'resolveNoFit', $report, 'B');
        $cancelled = $w->do('trouble_shooter', 'cancelTransfer', $resolved->taskId);

        Assert::same([[40, 30], [60, 0]], [$w->stock($item, 'A'), $w->stock($item, 'R')]);
        Assert::same([$owner, null], [$w->ownerOf('R'), $w->ownerOf('B')]);
        Assert::same(['OPEN', 'CANCELLED'], [$w->reportStatus($report), $w->task($resolved->taskId)['status']]);
        $operation = $w->rows('SELECT * FROM stock_operations WHERE id = ?', [$cancelled->operationId])[0];
        Assert::same(['REVERSAL', $resolved->operationId], [$operation['movement_type'], $operation['reverses_operation_id']]);
        Assert::same([['A', 'AVAILABLE', -60], ['R', 'AVAILABLE', 60]], $w->movements($cancelled->operationId));

        // Az újranyitott jelzés ismét rendezhető.
        $w->do('trouble_shooter', 'resolveNoFit', $report, 'C');
        Assert::same([100, 30], $w->stock($item, 'A'));
    });

    $suite->integration('AC-38 Megkezdett kivételes áthelyezés csak mindkét hely szkennelésével mondható le', static function (World $w): void {
        [, $item] = $w->example();
        $task = $w->resolveNoFit();
        $w->pickUp($task);
        foreach ([[], ['A'], ['A', 'B'], ['A', 'A'], ['R', 'A'], ['R', 'R']] as $scanned) {
            $w->refused(ErrorCode::WrongLocation, $w->call('trouble_shooter', 'cancelTransfer', $task, ...$scanned));
        }
        Assert::same([[100, 30], null], [$w->stock($item, 'A'), $w->stock($item, 'R')]);
        $w->do('trouble_shooter', 'cancelTransfer', $task, 'A', 'R');
        Assert::same([[40, 30], [60, 0]], [$w->stock($item, 'A'), $w->stock($item, 'R')]);
        Assert::same('CANCELLED', $w->task($task)['status']);
    });

    $suite->integration('AC-26 Túl nagy foglaltságnál a lemondás elutasítva, a célhely módosítható', static function (World $w): void {
        [$owner, $item] = $w->example();
        $task = $w->resolveNoFit();
        $w->run($w->reserveCall($owner, $item, 20));
        $w->refused(ErrorCode::CancelBelowReserved, $w->call('trouble_shooter', 'cancelTransfer', $task));
        $w->do('trouble_shooter', 'changeTransferTarget', $task, 'C');
        Assert::same($w->locations['C'], $w->task($task)['target_location_id']);
    });

    $suite->integration('AC-26 Pontosan a foglaltságot meghagyó lemondás még engedett', static function (World $w): void {
        [$owner, $item] = $w->example();
        $task = $w->resolveNoFit();
        $w->run($w->reserveCall($owner, $item, 10));
        $w->do('trouble_shooter', 'cancelTransfer', $task);
        Assert::same([40, 40], $w->stock($item, 'A'));
    });

    $suite->integration('Átvételi helynél nagyobb jelzés és összerendelés nélküli cikk jelzése elutasítva', static function (World $w): void {
        [$owner] = $w->example();
        $w->refused(ErrorCode::InsufficientStock, $w->call('warehouse_worker', 'reportNoFit', 'R', 'P-1', 61));
        $w->receive($owner, $w->item($owner, 'P-2'), 'R', 5);
        $w->refused(ErrorCode::ItemHasNoLocation, $w->call('warehouse_worker', 'reportNoFit', 'R', 'P-2', 5));
    });
};
