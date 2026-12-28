<?php

declare(strict_types=1);

use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Suite;
use Tests\Support\World;

return static function (Suite $suite): void {
    $start = static function (World $w, bool $pickedUp = false): int {
        [, $item] = $w->example();
        $task = $w->do('warehouse_manager', 'startTransfer', $item, 'B')->taskId;
        if ($pickedUp) {
            $w->pickUp($task);
        }

        return $task;
    };
    $confirm = static fn (World $w, int $task, string $target = 'B', ?int $found = null, string $source = 'A', string $item = 'P-1', bool $empty = true)
        => $w->call('warehouse_worker', 'confirmTransfer', $task, $source, $item, $target, $empty, $found);

    $suite->integration('AC-19 Az igazolásig nincs TRANSFER naplósor, és az összerendelés a régi', static function (World $w) use ($start, $confirm): void {
        $task = $start($w, true);
        $item = (int) $w->task($task)['item_id'];
        Assert::same(0, $w->count('stock_operations', "movement_type = 'TRANSFER'"));
        Assert::same(['A', [40, 30], null], [$w->assignedTo($item), $w->stock($item, 'A'), $w->ownerOf('B')]);

        $result = $w->run($confirm($w, $task));
        Assert::same([['A', 'AVAILABLE', -40], ['B', 'AVAILABLE', 40]], $w->movements($result->operationId));
        Assert::same(['B', [40, 30], null], [$w->assignedTo($item), $w->stock($item, 'B'), $w->ownerOf('A')]);
        Assert::same('COMPLETED', $w->task($task)['status']);
    });

    $suite->integration('AC-20 A lefoglalt célhely más kijelölésnek, áthelyezésnek és feloldásnak sem célja', static function (World $w) use ($start): void {
        $start($w);
        $owner = $w->ownerOf('A');
        $w->atNewPart($owner, $w->item($owner, 'P-2'), 'N', 5);
        $w->receive($owner, $w->item($owner, 'P-3'), 'Z', 5, StockStatus::Damaged);
        $other = $w->stocked($owner, 'P-4', 'D', 5);
        $w->refused(ErrorCode::LocationNotFree, $w->assignCall('N', 'P-2', 'B'));
        $w->refused(ErrorCode::LocationNotFree, $w->call('warehouse_manager', 'startTransfer', $other, 'B'));
        $w->refused(
            ErrorCode::LocationWrongType,
            $w->call('trouble_shooter', 'startUnblock', 'Z', 'P-3', StockStatus::Damaged, 5, 'B'),
        );
    });

    $suite->integration('AC-21 Rossz célhely, forráshely vagy cikk szkennelésénél nincs könyvelés', static function (World $w) use ($start, $confirm): void {
        $task = $start($w, true);
        $w->item($w->ownerOf('A'), 'P-2');
        $e = $w->refused(ErrorCode::WrongLocation, $confirm($w, $task, 'C'));
        Assert::same('B', $e->details['expected_location']);
        $w->refused(ErrorCode::WrongLocation, $confirm($w, $task, source: 'C'));
        $w->refused(ErrorCode::WrongItem, $confirm($w, $task, item: 'P-2'));
        $w->refused(ErrorCode::SourceNotEmpty, $confirm($w, $task, empty: false));
        Assert::same('IN_PROGRESS', $w->task($task)['status']);
    });

    $suite->integration('AC-22 Az igazolás a meg nem kezdett szedéseket az új helyre irányítja (csatlakozási pont)', static function (World $w) use ($start, $confirm): void {
        $task = $start($w, true);
        $item = (int) $w->task($task)['item_id'];
        $w->modules->redirects = [];
        $w->run($confirm($w, $task));
        Assert::same([[$w->ownerOf('B'), $item, $w->locations['A'], $w->locations['B']]], $w->modules->redirects);
    });

    $suite->integration('AC-23 PENDING áthelyezés lemondása után minden változatlan, a célhely szabad', static function (World $w) use ($start): void {
        $task = $start($w);
        $before = $w->snapshot();
        $w->do('warehouse_manager', 'cancelTransfer', $task);
        $after = $w->snapshot();
        foreach (['stock', 'stock_operations', 'stock_movements', 'location_assignments', 'locations'] as $table) {
            Assert::same($before[$table], $after[$table], "Megváltozott: {$table}");
        }
        $w->stocked($w->ownerOf('A'), 'P-2', 'B', 5);
    });

    $suite->integration('AC-24 Megkezdett áthelyezés csak a forráshely szkennelésével mondható le', static function (World $w) use ($start): void {
        $task = $start($w, true);
        $w->refused(ErrorCode::WrongLocation, $w->call('trouble_shooter', 'cancelTransfer', $task));
        $w->refused(ErrorCode::WrongLocation, $w->call('trouble_shooter', 'cancelTransfer', $task, 'B'));
        $w->do('trouble_shooter', 'cancelTransfer', $task, 'A');
        Assert::same('CANCELLED', $w->task($task)['status']);
    });

    $suite->integration('AC-27 Eltérő darabszám: a teljes mennyiség kerül át, az eltérésről leltárkérés készül', static function (World $w) use ($confirm): void {
        [, $item] = $w->example();
        $task = $w->resolveNoFit(20);
        $w->pickUp($task);
        $result = $w->run($confirm($w, $task, found: 57));
        Assert::same([60, 30], $w->stock($item, 'B'));
        Assert::same(57, $w->task($task)['found_quantity']);
        $request = $w->rows('SELECT * FROM count_requests')[0];
        Assert::same(
            [$result->countRequestId, $w->locations['B'], $item, 'TRANSFER_DIFFERENCE', $task],
            [$request['id'], $request['location_id'], $request['item_id'], $request['reason_code'], $request['transfer_task_id']],
        );
    });

    foreach (['egyező' => 40, 'meg nem adott' => null] as $case => $found) {
        $suite->integration("AC-27 {$case} darabszámnál nincs leltárkérés", static function (World $w) use ($start, $confirm, $found): void {
            $task = $start($w, true);
            $w->run($confirm($w, $task, found: $found));
            Assert::same([0, null], [$w->count('count_requests'), $w->task($task)['found_quantity']]);
        });
    }

    $suite->integration('AC-27 Nulla talált darab is eltérés', static function (World $w) use ($start, $confirm): void {
        $task = $start($w, true);
        $w->run($confirm($w, $task, found: 0));
        Assert::same([1, 0], [$w->count('count_requests'), $w->task($task)['found_quantity']]);
    });

    $suite->integration('Fel nem vett áthelyezés nem igazolható', static function (World $w) use ($start, $confirm): void {
        $task = $start($w);
        $w->refused(ErrorCode::TaskNotPickedUp, $confirm($w, $task));
        $w->refused(ErrorCode::WrongLocation, $w->call('warehouse_worker', 'pickUpTransfer', $task, 'C'));
    });

    $suite->integration('Megkezdett áthelyezést másik dolgozó átvehet (3.4)', static function (World $w) use ($start, $confirm): void {
        $task = $start($w, true);
        $second = $w->actorLimitedTo($w->ownerOf('A'));
        $taken = $w->refused(ErrorCode::TaskTaken, $w->call('warehouse_worker', 'pickUpTransfer', $task, 'A')->by($second));
        $name = $w->column('SELECT display_name FROM users WHERE id = ?', [$w->actor('warehouse_worker')->userId])[0];
        Assert::same(['executor_name' => $name], $taken->details);
        Assert::contains($name, $taken->getMessage());
        // A saját feladat megerősítés nélkül is újra felvehető.
        $w->pickUp($task);
        $w->run($w->call('warehouse_worker', 'pickUpTransfer', $task, 'A', true)->by($second));
        Assert::same(['IN_PROGRESS', $second->userId], [$w->task($task)['status'], $w->task($task)['executor_id']]);
        Assert::same(1, $w->count('audit_log', "action = 'transfer.take_over'"));
        $w->run($confirm($w, $task)->by($second));
    });

    $suite->integration('Lezárt áthelyezés nem igazolható, nem vehető fel és nem mondható le újra', static function (World $w) use ($start, $confirm): void {
        $task = $start($w, true);
        $w->run($confirm($w, $task));
        $w->refused(ErrorCode::TaskClosed, $confirm($w, $task));
        $w->refused(ErrorCode::TaskClosed, $w->call('warehouse_worker', 'pickUpTransfer', $task, 'A'));
        $w->refused(ErrorCode::TaskClosed, $w->call('warehouse_manager', 'cancelTransfer', $task, 'A'));
        $w->refused(ErrorCode::TaskClosed, $w->call('warehouse_manager', 'changeTransferTarget', $task, 'C'));
    });

    $suite->integration('Megkezdett feladat korábbi célhelye az üresség igazolásáig foglalt (3.4)', static function (World $w) use ($start, $confirm): void {
        $task = $start($w, true);
        $owner = $w->ownerOf('A');
        $w->do('trouble_shooter', 'changeTransferTarget', $task, 'C');
        $w->atNewPart($owner, $w->item($owner, 'P-2'), 'N', 5);
        $toOld = $w->assignCall('N', 'P-2', 'B');
        $w->refused(ErrorCode::LocationNotFree, $toOld);
        $w->refused(ErrorCode::PreviousTargetNotConfirmed, $confirm($w, $task, 'C'));
        $w->refused(ErrorCode::WrongLocation, $w->call('warehouse_worker', 'confirmPreviousTargetEmpty', $task, 'C'));
        $w->do('warehouse_worker', 'confirmPreviousTargetEmpty', $task, 'B');
        $w->run($toOld);
        $w->run($confirm($w, $task, 'C'));
        $w->refused(ErrorCode::TaskClosed, $w->call('warehouse_worker', 'confirmPreviousTargetEmpty', $task, 'B'));
    });

    $suite->integration('Meg nem kezdett feladat korábbi célhelye azonnal felszabadul', static function (World $w) use ($start): void {
        $task = $start($w);
        $w->do('warehouse_manager', 'changeTransferTarget', $task, 'C');
        $w->stocked($w->ownerOf('A'), 'P-2', 'B', 5);
        $w->refused(ErrorCode::NoPreviousTarget, $w->call('warehouse_worker', 'confirmPreviousTargetEmpty', $task, 'B'));
    });

    $suite->integration('LOCKED forráshelyről a teljes készlet áthelyezhető (3.4)', static function (World $w) use ($confirm): void {
        [, $item] = $w->example();
        $w->setLocationStatus('A', 'LOCKED');
        $task = $w->do('warehouse_manager', 'startTransfer', $item, 'B')->taskId;
        $w->pickUp($task);
        $w->run($confirm($w, $task));
        Assert::same([40, 30], $w->stock($item, 'B'));
    });

    $suite->integration('COUNTING forráshelyről áthelyezés nem indítható (3.4)', static function (World $w): void {
        [, $item] = $w->example();
        $w->setLocationStatus('A', 'COUNTING');
        $w->refused(ErrorCode::LocationStatusNotAllowed, $w->call('warehouse_manager', 'startTransfer', $item, 'B'));
    });

    $suite->integration('Megkezdett szedés mellett áthelyezés nem indítható (3.4)', static function (World $w): void {
        [, $item] = $w->example();
        $w->modules->startedPick = true;
        $w->refused(ErrorCode::PickInProgress, $w->call('warehouse_manager', 'startTransfer', $item, 'B'));
    });

    foreach (['LOCKED', 'COUNTING', 'INACTIVE'] as $status) {
        $suite->integration("{$status} célhelyre áthelyezés nem indítható", static function (World $w) use ($status): void {
            [, $item] = $w->example();
            $w->setLocationStatus('B', $status);
            $w->refused(ErrorCode::LocationStatusNotAllowed, $w->call('warehouse_manager', 'startTransfer', $item, 'B'));
        });
    }

    $suite->integration('Készlet nélküli vagy összerendeletlen cikk nem helyezhető át', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 5);
        $w->location('Z', 'BLOCKED');
        $w->location('B');
        $task = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged);
        $w->refused(ErrorCode::OpenTaskOnLocation, $w->call('warehouse_manager', 'startTransfer', $item, 'B'));
        $w->do('warehouse_worker', 'confirmBlock', $task->taskId, 'Z');
        $w->refused(ErrorCode::InsufficientStock, $w->call('warehouse_manager', 'startTransfer', $item, 'B'));
        $w->refused(ErrorCode::ItemHasNoLocation, $w->call('warehouse_manager', 'startTransfer', $w->item($owner, 'P-2'), 'B'));
    });

    $suite->integration('Nyitott áthelyezés alatt a cikk más mozgása és második áthelyezése tiltott', static function (World $w) use ($start): void {
        $item = (int) $w->task($start($w))['item_id'];
        $w->refused(ErrorCode::ItemInTransfer, $w->unpackCall(5));
        $w->refused(ErrorCode::ItemInTransfer, $w->call('warehouse_worker', 'reportNoFit', $w->openPackage, 'P-1', 5));
        $w->refused(ErrorCode::ItemInTransfer, $w->call('warehouse_manager', 'startTransfer', $item, 'C'));
        $w->refused(ErrorCode::ItemInTransfer, $w->call(
            'trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged,
        ));
    });
};
