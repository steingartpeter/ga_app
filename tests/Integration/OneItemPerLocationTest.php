<?php

declare(strict_types=1);

use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Call;
use Tests\Support\Suite;
use Tests\Support\World;

/** Átvételi, új cikk és zárolt helyen egyszerre egyetlen cikk állhat (spec-01, 4.1; spec-04, AC-155 és AC-156). */
return static function (Suite $suite): void {
    $receive = static fn (World $w, int $owner, int $item, string $location, int $quantity, StockStatus $status = StockStatus::Available): Call
        => $w->receiveCall($owner, $item, $location, $quantity, $status);
    $putAway = static fn (World $w, string $from, string $number, int $quantity, string $to): Call
        => $w->call('warehouse_worker', 'putAway', $from, $number, $quantity, $to);
    $block = static fn (World $w, string $from, string $number, int $quantity, StockStatus $status = StockStatus::Available): Call
        => $w->call('trouble_shooter', 'startBlock', $from, $number, $status, $quantity, 'Z', StockStatus::Damaged);
    /** Az elutasítás megnevezi a helyet és a rajta álló cikket, és semmi nem változik. */
    $occupied = static function (World $w, Call $call, string $location, string $number): void {
        $e = $w->refused(ErrorCode::LocationHasOtherItem, $call);
        Assert::same("A(z) {$location} helyen már más cikk áll: {$number}. Válasszon másik helyet.", $e->getMessage());
        Assert::same(['location' => $location, 'item_number' => $number], $e->details);
    };
    /** T1 két cikke, P-1 és P-2; R1, R2 átvételi, N1, N2 új cikk, Z zárolt hely. @return array{int, int, int} */
    $setUp = static function (World $w): array {
        $owner = $w->owner('T1');
        foreach (['R1' => 'RECEIVING', 'R2' => 'RECEIVING', 'N1' => 'NEW_PART', 'N2' => 'NEW_PART', 'Z' => 'BLOCKED'] as $code => $type) {
            $w->location($code, $type);
        }

        return [$owner, $w->item($owner, 'P-1'), $w->item($owner, 'P-2')];
    };

    $suite->integration('AC-155 Átvétel más cikk helyére elutasítva; más tulajdonosnál a cikk nem derül ki', static function (World $w) use ($setUp, $receive, $occupied): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'R1', 5));
        foreach ([StockStatus::Available, StockStatus::Damaged] as $status) {
            $occupied($w, $receive($w, $owner, $second, 'R1', 3, $status), 'R1', 'P-1');
        }
        $w->run($receive($w, $owner, $second, 'R2', 3));

        // Azonos cikkszám másik tulajdonosnál: továbbra is a tulajdonos az ok, megnevezés nélkül.
        $other = $w->owner('T2');
        $e = $w->refused(ErrorCode::LocationNotUsable, $receive($w, $other, $w->item($other, 'P-9'), 'R1', 1));
        Assert::notContains('P-1', $e->getMessage() . json_encode($e->details));
    });

    $suite->integration('AC-155 Betárolás és feloldás más cikk NEW_PART helyére elutasítva; a kitűzött feloldás is foglalja a helyet', static function (World $w) use ($setUp, $receive, $putAway, $block, $occupied): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'R1', 5));
        $w->run($receive($w, $owner, $second, 'R2', 5));
        $w->run($putAway($w, 'R1', 'P-1', 2, 'N1'));
        $occupied($w, $putAway($w, 'R2', 'P-2', 2, 'N1'), 'N1', 'P-1');
        $w->run($putAway($w, 'R1', 'P-1', 1, 'N1'));

        $task = $w->run($block($w, 'R2', 'P-2', 2))->taskId;
        $w->do('warehouse_worker', 'confirmBlock', $task, 'Z');
        $unblock = static fn (string $target): Call => $w->call('trouble_shooter', 'startUnblock', 'Z', 'P-2', StockStatus::Damaged, 2, $target);
        $occupied($w, $unblock('N1'), 'N1', 'P-1');
        $task = $w->run($unblock('N2'))->taskId;
        Assert::same(null, $w->ownerOf('N2'), 'A hely a könyvelésben még üres.');
        $occupied($w, $putAway($w, 'R1', 'P-1', 1, 'N2'), 'N2', 'P-2');
        $w->do('warehouse_worker', 'confirmUnblock', $task, 'N2');
        Assert::same([[3, 0], [2, 0]], [$w->stock($first, 'N1'), $w->stock($second, 'N2')]);
    });

    $suite->integration('AC-155 Zárolás más cikk helyére elutasítva; az elindított zárolás foglalja a helyet, és igazolható', static function (World $w) use ($setUp, $receive, $block, $occupied): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'R1', 5));
        $w->run($receive($w, $owner, $second, 'R2', 5));
        $task = $w->run($block($w, 'R1', 'P-1', 2))->taskId;
        // Úton lévő áru: a helyen még nincs készlet.
        $occupied($w, $block($w, 'R2', 'P-2', 1), 'Z', 'P-1');
        $same = $w->run($block($w, 'R1', 'P-1', 1))->taskId;
        $w->do('warehouse_worker', 'confirmBlock', $task, 'Z');
        $w->do('warehouse_worker', 'confirmBlock', $same, 'Z');
        $occupied($w, $block($w, 'R2', 'P-2', 1), 'Z', 'P-1');
        $w->do('warehouse_manager', 'scrap', 'Z', 'P-1', StockStatus::Damaged, 3, 'Törött');
        $w->do('warehouse_worker', 'confirmBlock', $w->run($block($w, 'R2', 'P-2', 1))->taskId, 'Z');
        Assert::same([null, [1, 0]], [$w->stock($first, 'Z', 'DAMAGED'), $w->stock($second, 'Z', 'DAMAGED')]);

        // A lemondott zárolás felszabadítja a helyet.
        $w->do('warehouse_manager', 'scrap', 'Z', 'P-2', StockStatus::Damaged, 1, 'Törött');
        $w->do('trouble_shooter', 'cancelBlocking', $w->run($block($w, 'R1', 'P-1', 1))->taskId);
        $w->run($block($w, 'R2', 'P-2', 1));
    });

    $suite->integration('AC-156 Ugyanaz a cikk minden állapotban egy helyen állhat; a kiürült hely más cikké lehet', static function (World $w) use ($setUp, $receive, $putAway, $block, $occupied): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'R1', 5));
        $w->run($receive($w, $owner, $first, 'R1', 2, StockStatus::Damaged));
        $w->setItemStatus($first, 'PHASING_OUT');
        Assert::same(StockStatus::OnHold, $w->run($w->receiveCall($owner, $first, 'R1', 1, advised: false))->stockStatus);
        $w->setItemStatus($first, 'ACTIVE');
        Assert::same([[5, 0], [2, 0], [1, 0]], [$w->stock($first, 'R1'), $w->stock($first, 'R1', 'DAMAGED'), $w->stock($first, 'R1', 'ON_HOLD')]);

        $w->run($putAway($w, 'R1', 'P-1', 5, 'N1'));
        // A sérült maradék is foglalja a helyet.
        $occupied($w, $receive($w, $owner, $second, 'R1', 1), 'R1', 'P-1');
        foreach ([[StockStatus::Damaged, 2], [StockStatus::OnHold, 1]] as [$status, $quantity]) {
            $w->do('warehouse_worker', 'confirmBlock', $w->run($block($w, 'R1', 'P-1', $quantity, $status))->taskId, 'Z');
        }
        $w->run($receive($w, $owner, $second, 'R1', 1));
        Assert::same([null, [1, 0]], [$w->stock($first, 'R1'), $w->stock($second, 'R1')]);
    });

    foreach (['lemondása' => false, 'igazolása' => true] as $label => $confirmed) {
        $suite->integration("A kivételes betárolás után fizikailag foglalt átvételi hely az áthelyezés {$label} után szabadul fel", static function (World $w) use ($receive, $putAway, $occupied, $confirmed): void {
            [$owner, $item] = $w->example();
            $task = $w->resolveNoFit();
            Assert::same([null, null], [$w->stock($item, 'R'), $w->ownerOf('R')], 'A hely a könyvelésben üres.');
            $second = $w->item($owner, 'P-2');
            $occupied($w, $receive($w, $owner, $second, 'R', 1), 'R', 'P-1');
            if ($confirmed) {
                $w->pickUp($task);
                $w->do('warehouse_worker', 'confirmTransfer', $task, 'A', 'P-1', 'B', true);
            } else {
                // Közben ugyanabból a cikkből érkezhet áru; a lemondást ez sem akadályozza.
                $w->run($receive($w, $owner, $item, 'R', 3));
                $w->do('trouble_shooter', 'cancelTransfer', $task);
                Assert::same([63, 0], $w->stock($item, 'R'));
                $occupied($w, $receive($w, $owner, $second, 'R', 1), 'R', 'P-1');
                $w->do('warehouse_worker', 'cancelNoFitReport', $w->column('SELECT id FROM no_fit_reports')[0]);
                $w->run($putAway($w, 'R', 'P-1', 63, 'A'));
            }
            $w->run($receive($w, $owner, $second, 'R', 1));
        });
    }

    $suite->integration('Az átvétel javítása foglalt helyen is működik, és nullára javítva felszabadítja a helyet', static function (World $w) use ($setUp, $receive, $putAway, $occupied): void {
        [$owner, $first, $second] = $setUp($w);
        $receipt = $w->run($receive($w, $owner, $first, 'R1', 5))->receiptId;
        $receipt = $w->do('trouble_shooter', 'correctReceipt', $receipt, 3, 'Elszámolás')->receiptId;
        $occupied($w, $receive($w, $owner, $second, 'R1', 1), 'R1', 'P-1');
        $w->do('trouble_shooter', 'correctReceipt', $receipt, 0, 'Elszámolás');
        $w->run($receive($w, $owner, $second, 'R1', 1));

        // Az áru már továbbment, a helyén más cikk áll: könyvelés nélkül leltárkérés készül.
        $receipt = $w->run($receive($w, $owner, $first, 'R2', 5))->receiptId;
        $w->run($putAway($w, 'R2', 'P-1', 5, 'N1'));
        $w->run($putAway($w, 'R1', 'P-2', 1, 'N2'));
        $w->run($receive($w, $owner, $second, 'R2', 4));
        Assert::true($w->do('trouble_shooter', 'correctReceipt', $receipt, 3, 'Elszámolás', 'N1')->countRequestId !== null, 'Nincs leltárkérés.');
        Assert::same([[5, 0], [4, 0]], [$w->stock($first, 'N1'), $w->stock($second, 'R2')]);
    });

    $suite->integration('A szabály előtt vegyesen feltöltött hely nem fogadhat új árut, de mindkét cikk elvihető és javítható', static function (World $w) use ($setUp, $receive, $putAway, $occupied): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'R1', 5));
        $receipt = $w->run($receive($w, $owner, $second, 'R2', 4))->receiptId;
        // A régi állapotot csak közvetlen adatmódosítás állíthatja elő: a P-2 könyvelése is az R1 helyre kerül.
        foreach (['stock', 'stock_movements'] as $table) {
            $w->sql("UPDATE {$table} SET location_id = ? WHERE item_id = ?", [$w->locations['R1'], $second]);
        }
        $w->sql("UPDATE locations SET owner_id = NULL WHERE barcode = 'R2'");

        $occupied($w, $receive($w, $owner, $first, 'R1', 1), 'R1', 'P-2');
        $occupied($w, $receive($w, $owner, $second, 'R1', 1), 'R1', 'P-1');
        $w->do('trouble_shooter', 'correctReceipt', $receipt, 3, 'Elszámolás');
        $w->run($putAway($w, 'R1', 'P-1', 5, 'N1'));
        $w->run($receive($w, $owner, $second, 'R1', 1));
        $w->run($putAway($w, 'R1', 'P-2', 4, 'N2'));
        Assert::same(null, $w->ownerOf('R1'));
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

    $suite->integration('AC-155 Két cikk egyidejű átvétele üres helyre: csak az első könyvelődik', static function (World $w) use ($setUp, $receive, $loses): void {
        [$owner, $first, $second] = $setUp($w);
        $loses($w, $receive($w, $owner, $first, 'R1', 5), $receive($w, $owner, $second, 'R1', 3), 'R1');
        Assert::same([[5, 0], null], [$w->stock($first, 'R1'), $w->stock($second, 'R1')]);
        Assert::same(1, $w->count('stock_operations'));
    });

    $suite->integration('AC-155 Két cikk egyidejű betárolása üres NEW_PART helyre: csak az első könyvelődik', static function (World $w) use ($setUp, $receive, $putAway, $loses): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'R1', 5));
        $w->run($receive($w, $owner, $second, 'R2', 3));
        $loses($w, $putAway($w, 'R1', 'P-1', 5, 'N1'), $putAway($w, 'R2', 'P-2', 3, 'N1'), 'N1');
        Assert::same([[5, 0], [3, 0], null], [$w->stock($first, 'N1'), $w->stock($second, 'R2'), $w->stock($second, 'N1')]);
    });

    $suite->integration('AC-155 Két cikk zárolásának egyidejű indítása üres helyre: csak az első indul el', static function (World $w) use ($setUp, $receive, $block, $loses): void {
        [$owner, $first, $second] = $setUp($w);
        $w->run($receive($w, $owner, $first, 'R1', 5));
        $w->run($receive($w, $owner, $second, 'R2', 3));
        $loses($w, $block($w, 'R1', 'P-1', 5), $block($w, 'R2', 'P-2', 3), 'Z');
        Assert::same([1, [3, 0]], [$w->count('transfer_tasks'), $w->stock($second, 'R2')]);
    });

    $suite->integration('Áthelyezés lemondása és más cikk átvétele ugyanarra a helyre: a lemondás sikerül', static function (World $w) use ($receive, $loses): void {
        [$owner, $item] = $w->example();
        $task = $w->resolveNoFit();
        $second = $w->item($owner, 'P-2');
        $loses($w, $w->call('trouble_shooter', 'cancelTransfer', $task), $receive($w, $owner, $second, 'R', 1), 'R');
        Assert::same([[60, 0], null], [$w->stock($item, 'R'), $w->stock($second, 'R')]);
    });
};
