<?php

declare(strict_types=1);

use App\Domain\Item\ItemStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Suite;
use Tests\Support\World;

return static function (Suite $suite): void {
    $suite->integration('AC-02 Más tulajdonos összerendelt, üres helyére nem lehet betárolni', static function (World $w): void {
        $w->location('A');
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $mine = $w->stocked($t1, 'P-1', 'A', 5);
        $w->location('Z', 'BLOCKED');
        $task = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged);
        $w->do('warehouse_worker', 'confirmBlock', $task->taskId, 'Z');
        Assert::same([0, 0], $w->stock($mine, 'A'), 'Az összerendelt hely nullás sora megmarad');
        $w->location('R2', 'RECEIVING');
        $w->receive($t2, $w->item($t2, 'P-1'), 'R2', 5);

        $e = $w->refused(
            ErrorCode::LocationNotUsable,
            $w->call('warehouse_worker', 'putAway', 'R2', 'P-1', 5, 'A'),
        );
        Assert::same('A tárhely nem használható ehhez az áruhoz.', $e->getMessage());
        Assert::notContains('T1', json_encode($e->details), 'A másik tulajdonos kiderül');
    });

    $suite->integration('AC-05 Első betárolás: készlet, összerendelés, tulajdonos és két naplósor', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('R', 'RECEIVING');
        $w->location('L1');
        $w->receive($owner, $item, 'R', 10);

        $result = $w->do('warehouse_worker', 'putAway', 'R', 'P-1', 10, 'L1');

        Assert::same(null, $w->stock($item, 'R'), 'Az R hely készlete');
        Assert::same([10, 0], $w->stock($item, 'L1'), 'Az L1 hely készlete');
        Assert::same('L1', $w->assignedTo($item));
        Assert::same([null, $owner], [$w->ownerOf('R'), $w->ownerOf('L1')], 'A helyek tulajdonosa');
        Assert::same(
            [['R', 'AVAILABLE', -10], ['L1', 'AVAILABLE', 10]],
            $w->movements($result->operationId),
        );
    });

    $suite->integration('AC-06 Rossz standard hely elutasítva, a válasz a jó helyet nevezi meg', static function (World $w): void {
        $w->example();
        $e = $w->refused(ErrorCode::WrongLocation, $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 10, 'B'));
        Assert::contains('A cikk helye: A', $e->getMessage());
    });

    $suite->integration('AC-10 Nullára fogyott aktív cikknek az eredeti helye marad', static function (World $w): void {
        [$owner, $item] = [$w->owner('T1'), 0];
        $item = $w->stocked($owner, 'P-1', 'A', 5);
        foreach (['Z' => 'BLOCKED', 'B' => 'STORAGE', 'R' => 'RECEIVING'] as $code => $type) {
            $w->location($code, $type);
        }
        $task = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::OnHold);
        $w->do('warehouse_worker', 'confirmBlock', $task->taskId, 'Z');
        $w->receive($owner, $item, 'R', 8);

        $e = $w->refused(ErrorCode::WrongLocation, $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 8, 'B'));
        Assert::same('A', $e->details['expected_location']);
        $w->do('warehouse_worker', 'putAway', 'R', 'P-1', 8, 'A');
        Assert::same([8, 0], $w->stock($item, 'A'));
    });

    $suite->integration('Részleges betárolásnál a maradék az átvételi helyen marad, a foglalás nem változik (3.2)', static function (World $w): void {
        [, $item] = $w->example();
        $w->do('warehouse_worker', 'putAway', 'R', 'P-1', 25, 'A');
        Assert::same([[35, 0], [65, 30]], [$w->stock($item, 'R'), $w->stock($item, 'A')]);
    });

    $suite->integration('A készletnél több darab nem tárolható be', static function (World $w): void {
        $w->example();
        $w->refused(ErrorCode::InsufficientStock, $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 61, 'A'));
    });

    $suite->integration('Azonos vonalkódnál a tulajdonost a kiinduló hely adja (3.1/5)', static function (World $w): void {
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $items = [$w->item($t1, 'P-1', '599000'), $w->item($t2, 'P-2', '599000')];
        $w->location('R2', 'RECEIVING');
        $w->location('A');
        $w->receive($t2, $items[1], 'R2', 3);
        $w->do('warehouse_worker', 'putAway', 'R2', '599000', 3, 'A');
        Assert::same([null, [3, 0]], [$w->stock($items[0], 'A'), $w->stock($items[1], 'A')]);
    });

    $suite->integration('Kétértelmű kód elutasítva: egyik cikk vonalkódja a másik cikkszáma', static function (World $w): void {
        $owner = $w->owner('T1');
        $w->item($owner, 'X-1');
        $w->location('R', 'RECEIVING');
        $w->location('A');
        $w->receive($owner, $w->item($owner, 'P-1', 'X-1'), 'R', 3);
        $w->refused(ErrorCode::ItemAmbiguous, $w->call('warehouse_worker', 'putAway', 'R', 'X-1', 3, 'A'));
    });

    foreach (['LOCKED' => 'lezárva', 'COUNTING' => 'leltár alatt', 'INACTIVE' => 'inaktív'] as $status => $label) {
        $suite->integration("{$status} célhelyre nem lehet betárolni, a válasz az okot megnevezi (6.)", static function (World $w) use ($status, $label): void {
            $w->example();
            $owner = $w->ownerOf('R');
            $w->receive($owner, $w->item($owner, 'P-2'), 'R', 5);
            $w->setLocationStatus('B', $status);
            $e = $w->refused(
                ErrorCode::LocationStatusNotAllowed,
                $w->call('warehouse_worker', 'putAway', 'R', 'P-2', 5, 'B'),
            );
            Assert::contains($label, $e->getMessage());
        });
    }

    foreach (['RECEIVING', 'PACKING', 'SHIPPING', 'BLOCKED'] as $type) {
        $suite->integration("Betárolni csak standard helyre lehet, {$type} helyre nem (4.3)", static function (World $w) use ($type): void {
            $owner = $w->owner('T1');
            $w->location('R', 'RECEIVING');
            $w->location('X', $type);
            $w->receive($owner, $w->item($owner, 'P-1'), 'R', 5);
            $w->refused(ErrorCode::LocationWrongType, $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 5, 'X'));
        });
    }

    $suite->integration('AC-31 Kivezetett cikk ON_HOLD állapottal vehető át, nem foglalható és nem tárolható be', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->setItemStatus($item, 'DISCONTINUED');
        $w->location('R', 'RECEIVING');
        $w->location('A');

        $result = $w->receive($owner, $item, 'R', 5);

        Assert::same(StockStatus::OnHold, $result->stockStatus);
        Assert::same([5, 0], $w->stock($item, 'R', 'ON_HOLD'));
        $w->refused(ErrorCode::ItemHasNoLocation, $w->reserveCall($owner, $item, 1));
        $w->refused(ErrorCode::ItemStatusNotAllowed, $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 5, 'A'));
    });

    $suite->integration('AC-31 Kivezetett cikk standard helyen álló készlete sem foglalható', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 5);
        $w->setItemStatus($item, 'DISCONTINUED');
        $w->refused(ErrorCode::ItemStatusNotAllowed, $w->reserveCall($owner, $item, 1));
        Assert::same([5, 0], $w->stock($item, 'A'));
    });

    $suite->integration('Kifutó cikk avizó nélkül ON_HOLD, avizóval szabályosan átvehető (3.6)', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->do('admin', 'changeStatus', $item, ItemStatus::PhasingOut);
        $w->location('R', 'RECEIVING');
        $w->location('A');
        $w->receive($owner, $item, 'R', 2, advised: false);
        $w->receive($owner, $item, 'R', 3, advised: true);
        Assert::same([[2, 0], [3, 0]], [$w->stock($item, 'R', 'ON_HOLD'), $w->stock($item, 'R')]);
        $w->refused(ErrorCode::InsufficientStock, $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 5, 'A'));
        $w->do('warehouse_worker', 'putAway', 'R', 'P-1', 3, 'A');
        Assert::same([3, 0], $w->stock($item, 'A'));
    });

    $suite->integration('Átvétel csak RECEIVING helyre és csak aktív tulajdonosnak könyvelhető', static function (World $w): void {
        [$owner, $item] = $w->example();
        $receive = static fn (string $to) => $w->call('warehouse_worker', 'receive', $owner, $item, $to, 1, StockStatus::Available, true);
        foreach (['A', 'B', 'Z'] as $location) {
            $w->refused(ErrorCode::LocationWrongType, $receive($location));
        }
        $w->sql("UPDATE owners SET status = 'INACTIVE' WHERE id = ?", [$owner]);
        $w->refused(ErrorCode::OwnerInactive, $receive('R'));
    });

    $suite->integration('Egy RECEIVING helyen két tulajdonos áruja nem állhat', static function (World $w): void {
        $w->example();
        $t2 = $w->owner('T2');
        $e = $w->refused(ErrorCode::LocationNotUsable, $w->call(
            'warehouse_worker', 'receive', $t2, $w->item($t2, 'P-1'), 'R', 1, StockStatus::Available, true,
        ));
        Assert::notContains('T1', $e->getMessage());
    });

    $suite->integration('A nyilvántartható legnagyobb darabszám fölé vitt átvétel üzleti hiba, könyvelés nélkül', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('R', 'RECEIVING');
        $w->receive($owner, $item, 'R', 2_147_483_647);
        $w->refused(ErrorCode::QuantityLimitExceeded, $w->call(
            'warehouse_worker', 'receive', $owner, $item, 'R', 1, StockStatus::Available, true,
        ));
        Assert::same([2_147_483_647, 0], $w->stock($item, 'R'));
    });
};
