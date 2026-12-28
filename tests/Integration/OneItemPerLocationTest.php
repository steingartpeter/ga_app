<?php

declare(strict_types=1);

use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Call;
use Tests\Support\Suite;
use Tests\Support\World;

/** Új cikk és zárolt helyen egyszerre egyetlen cikk állhat (spec-01, 4.1; spec-04, AC-155 és AC-156). */
return static function (Suite $suite): void {
    $receive = static fn (World $w, int $owner, int $item, string $location, int $quantity, StockStatus $status = StockStatus::Available): Call
        => $w->receiveCall($owner, $item, $location, $quantity, $status);
    $block = static fn (World $w, string $from, string $number, int $quantity): Call
        => $w->call('trouble_shooter', 'startBlock', $from, $number, StockStatus::Available, $quantity, 'Z', StockStatus::Damaged);
    /** Az elutasítás megnevezi a helyet és a rajta álló cikket, és semmi nem változik. */
    $occupied = static function (World $w, Call $call, string $location, string $number): void {
        $e = $w->refused(ErrorCode::LocationHasOtherItem, $call);
        Assert::same("A(z) {$location} helyen már más cikk áll: {$number}. Válasszon másik helyet.", $e->getMessage());
        Assert::same(['location' => $location, 'item_number' => $number], $e->details);
    };
    /** T1 két cikke, P-1 és P-2; N1, N2, N3 új cikk, Z zárolt hely. @return array{int, int, int} */
    $setUp = static function (World $w): array {
        $owner = $w->owner('T1');
        foreach (['N1' => 'NEW_PART', 'N2' => 'NEW_PART', 'N3' => 'NEW_PART', 'Z' => 'BLOCKED'] as $code => $type) {
            $w->location($code, $type);
        }

        return [$owner, $w->item($owner, 'P-1'), $w->item($owner, 'P-2')];
    };

    foreach (['N1' => StockStatus::Available, 'Z' => StockStatus::Damaged] as $location => $status) {
        $suite->integration("AC-155 Könyvelés más cikk {$location} helyére elutasítva; más tulajdonosnál a cikk nem derül ki", static function (World $w) use ($setUp, $receive, $occupied, $location, $status): void {
            [$owner, $first, $second] = $setUp($w);
            $w->run($receive($w, $owner, $first, $location, 5, $status));
            $occupied($w, $receive($w, $owner, $second, $location, 3, $status), $location, 'P-1');
            $w->run($receive($w, $owner, $first, $location, 1, $status));

            // Azonos cikkszám másik tulajdonosnál: a tulajdonos az ok, megnevezés nélkül.
            $other = $w->owner('T2');
            $e = $w->refused(ErrorCode::LocationNotUsable, $receive($w, $other, $w->item($other, 'P-9'), $location, 1, $status));
            Assert::notContains('P-1', $e->getMessage() . json_encode($e->details));
        });
    }

    $suite->integration('AC-155 Feloldás más cikk NEW_PART helyére elutasítva; a kitűzött feloldás is foglalja a helyet', static function (World $w) use ($setUp, $receive, $occupied): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'N1', 3));
        $w->run($receive($w, $owner, $second, 'Z', 2, StockStatus::Damaged));
        $unblock = static fn (string $target): Call => $w->call('trouble_shooter', 'startUnblock', 'Z', 'P-2', StockStatus::Damaged, 2, $target);
        $occupied($w, $unblock('N1'), 'N1', 'P-1');
        $task = $w->run($unblock('N2'))->taskId;
        Assert::same(null, $w->ownerOf('N2'), 'A hely a könyvelésben még üres.');
        $occupied($w, $receive($w, $owner, $first, 'N2', 1), 'N2', 'P-2');
        $w->do('warehouse_worker', 'confirmUnblock', $task, 'N2');
        Assert::same([[3, 0], [2, 0]], [$w->stock($first, 'N1'), $w->stock($second, 'N2')]);
    });

    $suite->integration('AC-155 Zárolás más cikk helyére elutasítva; az elindított zárolás foglalja a helyet, és igazolható', static function (World $w) use ($setUp, $receive, $block, $occupied): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'N1', 5));
        $w->run($receive($w, $owner, $second, 'N2', 5));
        $task = $w->run($block($w, 'N1', 'P-1', 2))->taskId;
        // Úton lévő áru: a helyen még nincs készlet.
        $occupied($w, $block($w, 'N2', 'P-2', 1), 'Z', 'P-1');
        $occupied($w, $receive($w, $owner, $second, 'Z', 1, StockStatus::Damaged), 'Z', 'P-1');
        $same = $w->run($block($w, 'N1', 'P-1', 1))->taskId;
        $w->do('warehouse_worker', 'confirmBlock', $task, 'Z');
        $w->do('warehouse_worker', 'confirmBlock', $same, 'Z');
        $occupied($w, $block($w, 'N2', 'P-2', 1), 'Z', 'P-1');
        $w->do('warehouse_manager', 'scrap', 'Z', 'P-1', StockStatus::Damaged, 3, 'Törött');
        $w->do('warehouse_worker', 'confirmBlock', $w->run($block($w, 'N2', 'P-2', 1))->taskId, 'Z');
        Assert::same([null, [1, 0]], [$w->stock($first, 'Z', 'DAMAGED'), $w->stock($second, 'Z', 'DAMAGED')]);

        // A lemondott zárolás felszabadítja a helyet.
        $w->do('warehouse_manager', 'scrap', 'Z', 'P-2', StockStatus::Damaged, 1, 'Törött');
        $w->do('trouble_shooter', 'cancelBlocking', $w->run($block($w, 'N1', 'P-1', 1))->taskId);
        $w->run($block($w, 'N2', 'P-2', 1));
    });

    $suite->integration('AC-156 A sérült és a visszatartott darab egy zárolt helyen állhat; a kiürült hely más cikké lehet', static function (World $w) use ($setUp, $receive, $occupied): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'Z', 2, StockStatus::Damaged));
        $w->setItemStatus($first, 'PHASING_OUT');
        Assert::same(StockStatus::OnHold, $w->run($w->receiveCall($owner, $first, 'Z', 1, advised: false))->stockStatus);
        Assert::same([[2, 0], [1, 0]], [$w->stock($first, 'Z', 'DAMAGED'), $w->stock($first, 'Z', 'ON_HOLD')]);
        $w->do('warehouse_manager', 'scrap', 'Z', 'P-1', StockStatus::Damaged, 2, 'Törött');
        // A visszatartott maradék is foglalja a helyet.
        $occupied($w, $receive($w, $owner, $second, 'Z', 1, StockStatus::Damaged), 'Z', 'P-1');
        $w->do('warehouse_manager', 'scrap', 'Z', 'P-1', StockStatus::OnHold, 1, 'Törött');
        $w->run($receive($w, $owner, $second, 'Z', 1, StockStatus::Damaged));
        Assert::same([null, [1, 0]], [$w->stock($first, 'Z', 'ON_HOLD'), $w->stock($second, 'Z', 'DAMAGED')]);
    });

    $suite->integration('A könyvelés javítása foglalt helyen is működik, és nullára javítva felszabadítja a helyet', static function (World $w) use ($setUp, $receive, $occupied): void {
        [$owner, $first, $second] = $setUp($w);
        $receipt = $w->run($receive($w, $owner, $first, 'N1', 5))->receiptId;
        $receipt = $w->do('trouble_shooter', 'correctReceipt', $receipt, 3, 'Elszámolás')->receiptId;
        $occupied($w, $receive($w, $owner, $second, 'N1', 1), 'N1', 'P-1');
        $w->do('trouble_shooter', 'correctReceipt', $receipt, 0, 'Elszámolás');
        $w->run($receive($w, $owner, $second, 'N1', 1));

        // Az áru már továbbment, a helyén más cikk áll: könyvelés nélkül leltárkérés készül.
        $w->location('A');
        $receipt = $w->run($receive($w, $owner, $first, 'N2', 5))->receiptId;
        $w->run($w->assignCall('N2', 'P-1', 'A'));
        $w->run($receive($w, $owner, $second, 'N2', 4));
        Assert::true($w->do('trouble_shooter', 'correctReceipt', $receipt, 3, 'Elszámolás')->countRequestId !== null, 'Nincs leltárkérés.');
        Assert::same([[5, 0], [4, 0]], [$w->stock($first, 'A'), $w->stock($second, 'N2')]);
    });

    $suite->integration('A szabály előtt vegyesen feltöltött hely nem fogadhat új árut, de mindkét cikk elvihető és javítható', static function (World $w) use ($setUp, $receive, $occupied): void {
        [$owner, $first, $second] = $setUp($w);
        $w->location('A');
        $w->location('B');
        $w->run($receive($w, $owner, $first, 'N1', 5));
        $receipt = $w->run($receive($w, $owner, $second, 'N2', 4))->receiptId;
        // A régi állapotot csak közvetlen adatmódosítás állíthatja elő: a P-2 könyvelése is az N1 helyre kerül.
        foreach (['stock', 'stock_movements'] as $table) {
            $w->sql("UPDATE {$table} SET location_id = ? WHERE item_id = ?", [$w->locations['N1'], $second]);
        }
        $w->sql("UPDATE locations SET owner_id = NULL WHERE barcode = 'N2'");

        $occupied($w, $receive($w, $owner, $first, 'N1', 1), 'N1', 'P-2');
        $occupied($w, $receive($w, $owner, $second, 'N1', 1), 'N1', 'P-1');
        $w->do('trouble_shooter', 'correctReceipt', $receipt, 3, 'Elszámolás');
        $w->run($w->assignCall('N1', 'P-1', 'A'));
        $w->run($receive($w, $owner, $second, 'N1', 1));
        $w->run($w->assignCall('N1', 'P-2', 'B'));
        Assert::same([null, [4, 0]], [$w->ownerOf('N1'), $w->stock($second, 'B')]);
    });

    // ---------------------------------------------------------------- Párhuzamos kérések valódi folyamatokkal

    /** Az első nyer; a második a zár feloldása után a friss tartalmat látja, deadlock nélkül. */
    $loses = static function (World $w, Call $winner, Call $loser, string $location): void {
        [$first, $second] = $w->race($winner, $loser);
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::LocationHasOtherItem);
        Assert::contains("{$location} helyen már más cikk áll: P-1", $second->error['message']);
        Assert::same([[], []], [$first->databaseErrors, $second->databaseErrors], 'Deadlock vagy időtúllépés');
    };

    foreach (['N1' => StockStatus::Available, 'Z' => StockStatus::Damaged] as $location => $status) {
        $suite->integration("AC-155 Két cikk egyidejű könyvelése üres {$location} helyre: csak az első könyvelődik", static function (World $w) use ($setUp, $receive, $loses, $location, $status): void {
            [$owner, $first, $second] = $setUp($w);
            $loses($w, $receive($w, $owner, $first, $location, 5, $status), $receive($w, $owner, $second, $location, 3, $status), $location);
            Assert::same([[5, 0], null], [$w->stock($first, $location, $status->value), $w->stock($second, $location, $status->value)]);
            Assert::same(1, $w->count('stock_operations'));
        });
    }

    $suite->integration('AC-155 Zárolás indítása és más cikk sérült darabjának könyvelése egyszerre: csak az első sikerül', static function (World $w) use ($setUp, $receive, $block, $loses): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'N1', 5));
        $loses($w, $block($w, 'N1', 'P-1', 5), $receive($w, $owner, $second, 'Z', 3, StockStatus::Damaged), 'Z');
        Assert::same([1, null], [$w->count('transfer_tasks'), $w->stock($second, 'Z', 'DAMAGED')]);
    });

    $suite->integration('AC-155 Két cikk zárolásának egyidejű indítása üres helyre: csak az első indul el', static function (World $w) use ($setUp, $receive, $block, $loses): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'N1', 5));
        $w->run($receive($w, $owner, $second, 'N2', 3));
        $loses($w, $block($w, 'N1', 'P-1', 5), $block($w, 'N2', 'P-2', 3), 'Z');
        Assert::same([1, [3, 0]], [$w->count('transfer_tasks'), $w->stock($second, 'N2')]);
    });
};
