<?php

declare(strict_types=1);

use App\Domain\Item\ItemStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Suite;
use Tests\Support\World;

return static function (Suite $suite): void {
    $suite->integration('AC-02 Más tulajdonos összerendelt, üres helyére a kolliból sem lehet betárolni', static function (World $w): void {
        $w->location('A');
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $mine = $w->stocked($t1, 'P-1', 'A', 5);
        $w->location('Z', 'BLOCKED');
        $task = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged);
        $w->do('warehouse_worker', 'confirmBlock', $task->taskId, 'Z');
        Assert::same([0, 0], $w->stock($mine, 'A'), 'Az összerendelt hely nullás sora megmarad');
        $e = $w->refused(ErrorCode::LocationWrongType, $w->receiveCall($t2, $w->item($t2, 'P-1'), 'A', 5));
        Assert::notContains('T1', $e->getMessage() . json_encode($e->details), 'A másik tulajdonos kiderül');

        // Standard helynek sem jelölhető ki.
        $w->atNewPart($t2, $w->column('SELECT id FROM items WHERE owner_id = ?', [$t2])[0], 'N2', 5);
        $e = $w->refused(ErrorCode::LocationNotUsable, $w->assignCall('N2', 'P-1', 'A'));
        Assert::same('A tárhely nem használható ehhez az áruhoz.', $e->getMessage());
        Assert::notContains('T1', json_encode($e->details), 'A másik tulajdonos kiderül');
    });

    $suite->integration('AC-05, AC-137 Új cikk a kolliból: egy RECEIPT a NEW_PART helyen, összerendelés nélkül; STORAGE elutasítva', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1', measured: false);
        $w->location('L1');
        $w->location('N', 'NEW_PART');
        $w->refused(ErrorCode::LocationWrongType, $w->receiveCall($owner, $item, 'L1', 10));
        $result = $w->receive($owner, $item, 'N', 10);
        Assert::same([[10, 0], null, 0], [$w->stock($item, 'N'), $w->assignedTo($item), $w->count('location_assignments')]);
        Assert::same([[['N', 'AVAILABLE', 10]], 1, $owner], [
            $w->movements($result->operationId), $w->count('stock_movements'), $w->ownerOf('N'),
        ]);
    });

    $suite->integration('AC-06, AC-136 Rossz standard hely elutasítva, a válasz a jó helyet nevezi meg; jó helynél egy RECEIPT készül', static function (World $w): void {
        $w->example();
        $e = $w->refused(ErrorCode::WrongLocation, $w->unpackCall(10, 'B'));
        Assert::contains('A cikk helye: A', $e->getMessage());
        Assert::same([['A', 'AVAILABLE', 10]], $w->movements($w->run($w->unpackCall(10))->operationId));
    });

    $suite->integration('AC-10 Nullára fogyott aktív cikknek az eredeti helye marad', static function (World $w): void {
        [$owner, $item] = [$w->owner('T1'), 0];
        $item = $w->stocked($owner, 'P-1', 'A', 5);
        foreach (['Z' => 'BLOCKED', 'B' => 'STORAGE'] as $code => $type) {
            $w->location($code, $type);
        }
        $task = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::OnHold);
        $w->do('warehouse_worker', 'confirmBlock', $task->taskId, 'Z');
        $e = $w->refused(ErrorCode::WrongLocation, $w->receiveCall($owner, $item, 'B', 8));
        Assert::same('A', $e->details['expected_location']);
        $w->receive($owner, $item, 'A', 8);
        Assert::same([8, 0], $w->stock($item, 'A'));
    });

    $suite->integration('Részleges betárolásnál a maradék a kolliban vár, a foglalás nem változik (3.2)', static function (World $w): void {
        [, $item] = $w->example();
        $w->run($w->unpackCall(25));
        Assert::same([[65, 30], [25], 'RECEIVING'], [
            $w->stock($item, 'A'), $w->received($w->openPackage), $w->noticeStatus($w->noticeOf($w->openPackage)),
        ]);
    });

    $suite->integration('Az új cikk helyen állónál több darab nem tárolható be', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('A');
        $w->atNewPart($owner, $item, 'N1', 1);
        $w->atNewPart($owner, $item, 'N2', 5);
        $w->run($w->assignCall('N1', 'P-1', 'A'));
        $w->refused(ErrorCode::InsufficientStock, $w->call('warehouse_worker', 'putAway', 'N2', 'P-1', 6, 'A'));
        $w->refused(ErrorCode::LocationWrongType, $w->call('warehouse_worker', 'putAway', 'A', 'P-1', 1, 'A'));
        $w->refused(ErrorCode::LocationWrongType, $w->call('warehouse_worker', 'putAway', $w->zone(), 'P-1', 1, 'A'));
    });

    $suite->integration('Azonos vonalkódnál a tulajdonost a kiinduló hely adja (3.1/5)', static function (World $w): void {
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $items = [$w->item($t1, 'P-1', '599000'), $w->item($t2, 'P-2', '599000')];
        $w->location('A');
        $w->atNewPart($t2, $items[1], 'N1', 1);
        $w->atNewPart($t2, $items[1], 'N2', 3);
        $w->run($w->assignCall('N1', '599000', 'A'));
        $w->do('warehouse_worker', 'putAway', 'N2', '599000', 3, 'A');
        Assert::same([null, [4, 0]], [$w->stock($items[0], 'A'), $w->stock($items[1], 'A')]);
    });

    $suite->integration('Kétértelmű kód elutasítva: egyik cikk vonalkódja a másik cikkszáma', static function (World $w): void {
        $owner = $w->owner('T1');
        $w->item($owner, 'X-1');
        $w->location('A');
        $w->atNewPart($owner, $w->item($owner, 'P-1', 'X-1'), 'N', 3);
        $w->refused(ErrorCode::ItemAmbiguous, $w->call('warehouse_worker', 'putAway', 'N', 'X-1', 3, 'A'));
    });

    foreach (['LOCKED' => 'lezárva', 'COUNTING' => 'leltár alatt', 'INACTIVE' => 'inaktív'] as $status => $label) {
        $suite->integration("{$status} célhelyre nem lehet betárolni, a válasz az okot megnevezi (6.)", static function (World $w) use ($status, $label): void {
            $w->example();
            $owner = $w->ownerOf('A');
            $w->location('N', 'NEW_PART', $status);
            $e = $w->refused(
                ErrorCode::LocationStatusNotAllowed,
                $w->receiveCall($owner, $w->item($owner, 'P-2'), 'N', 5),
            );
            Assert::contains($label, $e->getMessage());
            // Összerendelt cikknél ugyanez a standard helyre érvényes; annak tulajdonosa van, így nem lehet inaktív.
            if ($status !== 'INACTIVE') {
                $w->setLocationStatus('A', $status);
                $w->refused(ErrorCode::LocationStatusNotAllowed, $w->unpackCall(5));
            }
        });
    }

    foreach (['RECEIVING', 'STORAGE', 'PACKING', 'SHIPPING', 'BLOCKED'] as $type) {
        $suite->integration("Standard hely nélküli cikk csak NEW_PART helyre tárolható be, {$type} helyre nem (4.3)", static function (World $w) use ($type): void {
            $owner = $w->owner('T1');
            $w->location('X', $type);
            $w->refused(ErrorCode::LocationWrongType, $w->receiveCall($owner, $w->item($owner, 'P-1'), 'X', 5));
        });
    }

    $suite->integration('AC-31 Kivezetett cikk csak BLOCKED helyre, ON_HOLD állapottal könyvelhető, és nem foglalható', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->setItemStatus($item, 'DISCONTINUED');
        foreach (['A' => 'STORAGE', 'N' => 'NEW_PART', 'Z' => 'BLOCKED'] as $code => $type) {
            $w->location($code, $type);
        }
        foreach (['A', 'N'] as $target) {
            $w->refused(ErrorCode::LocationWrongType, $w->receiveCall($owner, $item, $target, 5));
        }

        $result = $w->receive($owner, $item, 'Z', 5);

        Assert::same(StockStatus::OnHold, $result->stockStatus);
        Assert::same([5, 0], $w->stock($item, 'Z', 'ON_HOLD'));
        $w->refused(ErrorCode::ItemHasNoLocation, $w->reserveCall($owner, $item, 1));
    });

    $suite->integration('AC-31 Kivezetett cikk standard helyen álló készlete sem foglalható', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 5);
        $w->setItemStatus($item, 'DISCONTINUED');
        $w->refused(ErrorCode::ItemStatusNotAllowed, $w->reserveCall($owner, $item, 1));
        Assert::same([5, 0], $w->stock($item, 'A'));
    });

    $suite->integration('Kifutó cikk avizó nélkül zárolt helyre ON_HOLD, avizóval szabályosan könyvelhető (3.6)', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->do('admin', 'changeStatus', $item, ItemStatus::PhasingOut);
        $w->location('N', 'NEW_PART');
        $w->location('Z', 'BLOCKED');
        $w->refused(ErrorCode::LocationWrongType, $w->receiveCall($owner, $item, 'N', 2, advised: false));
        $w->receive($owner, $item, 'Z', 2, advised: false);
        $w->refused(ErrorCode::LocationWrongType, $w->receiveCall($owner, $item, 'Z', 3));
        $w->receive($owner, $item, 'N', 3);
        Assert::same([[2, 0], [3, 0]], [$w->stock($item, 'Z', 'ON_HOLD'), $w->stock($item, 'N')]);
    });

    $suite->integration('Inaktív tulajdonos áruja nem könyvelhető', static function (World $w): void {
        [$owner] = $w->example();
        $w->sql("UPDATE owners SET status = 'INACTIVE' WHERE id = ?", [$owner]);
        $w->refused(ErrorCode::OwnerInactive, $w->unpackCall(1));
    });

    $suite->integration('AC-62 Egy BLOCKED helyen két tulajdonos áruja nem állhat, és a másik nem derül ki', static function (World $w): void {
        [$owner, $item] = $w->example();
        $w->receive($owner, $item, 'Z', 1, StockStatus::Damaged);
        $t2 = $w->owner('T2');
        $e = $w->refused(ErrorCode::LocationNotUsable, $w->receiveCall($t2, $w->item($t2, 'P-1'), 'Z', 1, StockStatus::Damaged));
        Assert::notContains('T1', $e->getMessage() . json_encode($e->details));
    });

    $suite->integration('A nyilvántartható legnagyobb darabszám fölé vitt átvétel üzleti hiba, könyvelés nélkül', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('N', 'NEW_PART');
        $w->receive($owner, $item, 'N', 2_147_483_647);
        $w->refused(ErrorCode::QuantityLimitExceeded, $w->receiveCall($owner, $item, 'N', 1));
        Assert::same([2_147_483_647, 0], $w->stock($item, 'N'));
    });
};
