<?php

declare(strict_types=1);

use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\Reference;
use App\Domain\Stock\ReservationLine;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Call;
use Tests\Support\Suite;
use Tests\Support\World;

return static function (Suite $suite): void {
    $block = static fn (World $w, int $quantity, string $source = 'A', string $target = 'Z'): Call => $w->call(
        'trouble_shooter', 'startBlock', $source, 'P-1', StockStatus::Available, $quantity, $target, StockStatus::Damaged,
    );
    $unblock = static fn (World $w, int $quantity, ?string $target = null, string $item = 'P-1'): Call => $w->call(
        'trouble_shooter', 'startUnblock', 'Z', $item, StockStatus::Damaged, $quantity, $target,
    );

    $suite->integration('AC-32 Zárolás: indítás után A 40/35, igazolás után A 35/30 és Z 5 sérült', static function (World $w) use ($block): void {
        [, $item] = $w->example();
        $task = $w->run($block($w, 5))->taskId;
        Assert::same([[40, 35], 0], [$w->stock($item, 'A'), $w->count('stock_operations', "movement_type = 'BLOCK'")]);

        $result = $w->do('warehouse_worker', 'confirmBlock', $task, 'Z');
        Assert::same([[35, 30], [5, 0], 'A'], [$w->stock($item, 'A'), $w->stock($item, 'Z', 'DAMAGED'), $w->assignedTo($item)]);
        Assert::same([['A', 'AVAILABLE', -5], ['Z', 'DAMAGED', 5]], $w->movements($result->operationId));
    });

    $suite->integration('AC-33 A szabad mennyiségnél több nem zárolható, pontosan annyi igen', static function (World $w) use ($block): void {
        [, $item] = $w->example();
        $w->refused(ErrorCode::InsufficientStock, $block($w, 11));
        $w->run($block($w, 10));
        Assert::same([40, 40], $w->stock($item, 'A'));
    });

    foreach (['készlete' => true, 'nyitott zárolása' => false] as $case => $confirmed) {
        $suite->integration("AC-34 T1 {$case} mellett T2 áruja nem vihető a BLOCKED helyre", static function (World $w) use ($block, $confirmed): void {
            $w->example();
            $task = $w->run($block($w, 5))->taskId;
            if ($confirmed) {
                $w->do('warehouse_worker', 'confirmBlock', $task, 'Z');
            }
            $w->stocked($w->owner('T2'), 'P-1', 'D', 5);
            $e = $w->refused(ErrorCode::LocationNotUsable, $block($w, 5, 'D'));
            Assert::notContains('T1', $e->getMessage() . json_encode($e->details));
            if (!$confirmed) {
                $w->do('trouble_shooter', 'cancelBlocking', $task);
                $w->run($block($w, 5, 'D'));
            }
        });
    }

    $suite->integration('Egy BLOCKED helyen egy tulajdonos több cikke is állhat (3.7)', static function (World $w) use ($block): void {
        [$owner, $item] = $w->example();
        $second = $w->stocked($owner, 'P-2', 'D', 5);
        $w->do('warehouse_worker', 'confirmBlock', $w->run($block($w, 5))->taskId, 'Z');
        $task = $w->do('trouble_shooter', 'startBlock', 'D', 'P-2', StockStatus::Available, 2, 'Z', StockStatus::OnHold);
        $w->do('warehouse_worker', 'confirmBlock', $task->taskId, 'Z');
        Assert::same([[5, 0], [2, 0]], [$w->stock($item, 'Z', 'DAMAGED'), $w->stock($second, 'Z', 'ON_HOLD')]);
    });

    $suite->integration('Zárolás lemondása visszaadja a foglalást, mozgás nélkül', static function (World $w) use ($block): void {
        [, $item] = $w->example();
        $operations = $w->count('stock_operations');
        $task = $w->run($block($w, 5))->taskId;
        $w->do('warehouse_manager', 'cancelBlocking', $task);
        Assert::same([[40, 30], $operations], [$w->stock($item, 'A'), $w->count('stock_operations')]);
        $w->refused(ErrorCode::TaskClosed, $w->call('warehouse_worker', 'confirmBlock', $task, 'Z'));
    });

    $suite->integration('Zárolás csak BLOCKED helyre és csak zárolt állapottal indítható', static function (World $w) use ($block): void {
        $w->example();
        foreach (['B', 'R'] as $target) {
            $w->refused(ErrorCode::LocationWrongType, $block($w, 5, 'A', $target));
        }
        $w->refused(ErrorCode::InvalidInput, $w->call(
            'trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Available,
        ));
        $w->location('Z2', 'BLOCKED');
        $task = $w->run($block($w, 5))->taskId;
        $w->refused(ErrorCode::WrongLocation, $w->call('warehouse_worker', 'confirmBlock', $task, 'Z2'));
    });

    $suite->integration('Átvételkor sérült áru csak BLOCKED helyre vihető (3.7)', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        foreach (['R' => 'RECEIVING', 'A' => 'STORAGE', 'Z' => 'BLOCKED'] as $code => $type) {
            $w->location($code, $type);
        }
        $w->receive($owner, $item, 'R', 4, StockStatus::Damaged);
        $w->refused(ErrorCode::InsufficientStock, $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 4, 'A'));
        $task = $w->do('trouble_shooter', 'startBlock', 'R', 'P-1', StockStatus::Damaged, 4, 'Z', StockStatus::Damaged);
        $w->do('warehouse_worker', 'confirmBlock', $task->taskId, 'Z');
        Assert::same([[4, 0], null], [$w->stock($item, 'Z', 'DAMAGED'), $w->assignedTo($item)]);
    });

    $suite->integration('Feloldás: a foglalás indításkor nő, igazoláskor a standard helyre kerül', static function (World $w) use ($block, $unblock): void {
        [, $item] = $w->example();
        $w->do('warehouse_worker', 'confirmBlock', $w->run($block($w, 5))->taskId, 'Z');
        $task = $w->run($unblock($w, 3))->taskId;
        Assert::same([[5, 3], [35, 30]], [$w->stock($item, 'Z', 'DAMAGED'), $w->stock($item, 'A')]);
        $w->refused(ErrorCode::InsufficientStock, $unblock($w, 3));
        $w->refused(ErrorCode::WrongLocation, $w->call('warehouse_worker', 'confirmUnblock', $task, 'B'));
        $w->do('warehouse_worker', 'confirmUnblock', $task, 'A');
        Assert::same([[2, 0], [38, 30]], [$w->stock($item, 'Z', 'DAMAGED'), $w->stock($item, 'A')]);
    });

    $suite->integration('Feloldás csak a cikk standard helyére indítható', static function (World $w) use ($block, $unblock): void {
        $w->example();
        $w->do('warehouse_worker', 'confirmBlock', $w->run($block($w, 5))->taskId, 'Z');
        $e = $w->refused(ErrorCode::WrongLocation, $unblock($w, 5, 'B'));
        Assert::same('A', $e->details['expected_location']);
    });

    $suite->integration('Összerendelés nélküli cikk feloldása első betárolás, a célhelyét lefoglalja (3.7)', static function (World $w) use ($unblock): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        foreach (['R' => 'RECEIVING', 'A' => 'STORAGE', 'B' => 'STORAGE', 'Z' => 'BLOCKED'] as $code => $type) {
            $w->location($code, $type);
        }
        $w->receive($owner, $item, 'R', 6, StockStatus::Damaged);
        $w->receive($owner, $item, 'R', 1);
        $w->receive($owner, $w->item($owner, 'P-2'), 'R', 1);
        $task = $w->do('trouble_shooter', 'startBlock', 'R', 'P-1', StockStatus::Damaged, 6, 'Z', StockStatus::Damaged);
        $w->do('warehouse_worker', 'confirmBlock', $task->taskId, 'Z');
        $w->refused(ErrorCode::ItemHasNoLocation, $unblock($w, 6));

        $task = $w->run($unblock($w, 6, 'A'))->taskId;
        Assert::same([null, null], [$w->assignedTo($item), $w->ownerOf('A')]);
        $w->refused(ErrorCode::LocationNotFree, $w->call('warehouse_worker', 'putAway', 'R', 'P-2', 1, 'A'));
        // Második standard hely nem nyílhat a függő feloldás mellett sem.
        $w->refused(ErrorCode::WrongLocation, $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 1, 'B'));
        $w->do('warehouse_worker', 'confirmUnblock', $task, 'A');
        Assert::same(['A', [6, 0], $owner], [$w->assignedTo($item), $w->stock($item, 'A'), $w->ownerOf('A')]);
    });

    $suite->integration('Kivezetett cikk nem oldható fel (3.7)', static function (World $w) use ($block, $unblock): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 5);
        $w->location('Z', 'BLOCKED');
        $w->do('warehouse_worker', 'confirmBlock', $w->run($block($w, 5))->taskId, 'Z');
        $w->setItemStatus($item, 'DISCONTINUED');
        $w->refused(ErrorCode::ItemStatusNotAllowed, $unblock($w, 5));
    });

    $suite->integration('Selejtezés indokkal, csak BLOCKED helyről, egy naplósorral', static function (World $w) use ($block): void {
        [, $item] = $w->example();
        $w->do('warehouse_worker', 'confirmBlock', $w->run($block($w, 5))->taskId, 'Z');
        $scrap = static fn (int $n, string $reason, string $from = 'Z', StockStatus $status = StockStatus::Damaged): Call
            => $w->call('warehouse_manager', 'scrap', $from, 'P-1', $status, $n, $reason);
        $w->refused(ErrorCode::InvalidInput, $scrap(5, '  '));
        $w->refused(ErrorCode::InsufficientStock, $scrap(6, 'Eltört'));
        $w->refused(ErrorCode::LocationWrongType, $scrap(5, 'Eltört', 'A', StockStatus::Available));
        $result = $w->run($scrap(5, 'Eltört'));
        Assert::same([['Z', 'DAMAGED', -5]], $w->movements($result->operationId));
        Assert::same([null, null], [$w->stock($item, 'Z', 'DAMAGED'), $w->ownerOf('Z')]);
        Assert::same('Eltört', $w->column('SELECT reason_text FROM stock_operations WHERE id = ?', [$result->operationId])[0]);
    });

    $suite->integration('Feloldásra lefoglalt zárolt áru nem selejtezhető', static function (World $w) use ($block, $unblock): void {
        $w->example();
        $w->do('warehouse_worker', 'confirmBlock', $w->run($block($w, 5))->taskId, 'Z');
        $w->run($unblock($w, 4));
        $w->refused(ErrorCode::InsufficientStock, $w->call(
            'warehouse_manager', 'scrap', 'Z', 'P-1', StockStatus::Damaged, 2, 'Eltört',
        ));
    });

    foreach (['AC-35 LOCKED' => 'LOCKED', 'COUNTING (12. döntés)' => 'COUNTING'] as $case => $status) {
        $suite->integration("{$case} helyen új foglalás nincs, a meglévő megmarad", static function (World $w) use ($status): void {
            [$owner, $item] = $w->example();
            $w->setLocationStatus('A', $status);
            $w->refused(ErrorCode::LocationStatusNotAllowed, $w->reserveCall($owner, $item, 1));
            Assert::same([40, 30], $w->stock($item, 'A'));
        });
    }

    $suite->integration('AC-35 LOCKED helyen a meglévő foglalás oldható', static function (World $w): void {
        [$owner, $item] = $w->example();
        $w->setLocationStatus('A', 'LOCKED');
        $w->run($w->releaseCall($owner, $item, 30));
        Assert::same([40, 0], $w->stock($item, 'A'));
    });

    $suite->integration('Foglalni csak a szabad mennyiséget lehet, átvételi helyről semmit', static function (World $w): void {
        [$owner, $item] = $w->example();
        $w->refused(ErrorCode::InsufficientStock, $w->reserveCall($owner, $item, 11));
        $w->run($w->reserveCall($owner, $item, 10));
        $w->refused(ErrorCode::InsufficientStock, $w->reserveCall($owner, $item, 1));
        $w->do('warehouse_worker', 'putAway', 'R', 'P-1', 1, 'A');
        $w->run($w->reserveCall($owner, $item, 1));
    });

    $suite->integration('Többsoros foglalás: mind vagy egyik sem, az azonos cikk sorai összeadódnak', static function (World $w): void {
        [$owner, $item] = $w->example();
        $second = $w->stocked($owner, 'P-2', 'D', 5);
        $reserve = static fn (ReservationLine ...$lines): Call
            => $w->call('order', 'reserve', $owner, new Reference('ORDER', 1), $lines);
        $w->refused(ErrorCode::InsufficientStock, $reserve(new ReservationLine($item, 10), new ReservationLine($second, 6)));
        $w->refused(ErrorCode::InsufficientStock, $reserve(new ReservationLine($item, 6), new ReservationLine($item, 5)));
        $w->refused(ErrorCode::InvalidInput, $reserve());
        $w->run($reserve(new ReservationLine($second, 5), new ReservationLine($item, 4), new ReservationLine($item, 6)));
        Assert::same([[40, 40], [5, 5]], [$w->stock($item, 'A'), $w->stock($second, 'D')]);
    });

    $suite->integration('A rendelés oldása a nyitott zárolás foglalásához nem nyúlhat', static function (World $w) use ($block): void {
        [$owner, $item] = $w->example();
        $w->run($block($w, 5));
        $w->refused(ErrorCode::InsufficientReservation, $w->releaseCall($owner, $item, 31));
        $w->run($w->releaseCall($owner, $item, 30));
        Assert::same([40, 5], $w->stock($item, 'A'));
        $w->refused(ErrorCode::InsufficientReservation, $w->releaseCall($owner, $item, 1));
    });
};
