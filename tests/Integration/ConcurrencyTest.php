<?php

declare(strict_types=1);

use App\Domain\Item\ItemStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\Reference;
use App\Domain\Stock\ReservationLine;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Call;
use Tests\Support\InjectedFault;
use Tests\Support\Suite;
use Tests\Support\World;

/** Külön PHP-folyamatok, külön kapcsolattal. A sorrendet megállási pont és a zárra várás megfigyelése adja. */
return static function (Suite $suite): void {
    $noDeadlock = static function (array $outcomes): void {
        foreach ($outcomes as $outcome) {
            Assert::same([], $outcome->databaseErrors, 'A zárolási sorrend miatt nem lehet deadlock vagy időtúllépés');
        }
    };
    /** Két új cikk két külön NEW_PART helyen és egy szabad standard hely. */
    $twoItems = static function (World $w, bool $sameOwner): array {
        $t1 = $w->owner('T1');
        $t2 = $sameOwner ? $t1 : $w->owner('T2');
        $w->location('L1');
        $items = [$w->item($t1, 'P-1'), $w->item($t2, 'P-2')];
        $w->atNewPart($t1, $items[0], 'N1', 10);
        $w->atNewPart($t2, $items[1], 'N2', 7);

        return $items;
    };

    foreach (['azonos' => true, 'eltérő' => false] as $label => $sameOwner) {
        $suite->integration("AC-07 Két új cikknek egyszerre jelölik ki ugyanazt a helyet, {$label} tulajdonos: egy nyer", static function (World $w) use ($twoItems, $sameOwner, $noDeadlock): void {
            $items = $twoItems($w, $sameOwner);
            [$first, $second] = $outcomes = $w->race(
                $w->assignCall('N1', 'P-1', 'L1'),
                $w->assignCall('N2', 'P-2', 'L1'),
            );
            $first->assertSuccess();
            $second->assertRefused($sameOwner ? ErrorCode::LocationNotFree : ErrorCode::LocationNotUsable);
            Assert::same([[10, 0], [7, 0], null], [$w->stock($items[0], 'L1'), $w->stock($items[1], 'N2'), $w->assignedTo($items[1])]);
            $noDeadlock($outcomes);
        });
    }

    foreach (['két' => 'N2', 'egy' => 'N1'] as $label => $secondSource) {
        $suite->integration("AC-08 Egy új cikknek egyszerre két helyet jelölnek ki, {$label} NEW_PART helyről: egy összerendelés, a válasz a nyertest nevezi meg", static function (World $w) use ($noDeadlock, $secondSource): void {
            $owner = $w->owner('T1');
            $item = $w->item($owner, 'P-1');
            $w->location('L1');
            $w->location('L2');
            $w->atNewPart($owner, $item, 'N1', 5);
            $w->atNewPart($owner, $item, 'N2', 5);
            [$first, $second] = $outcomes = $w->race(
                $w->assignCall('N1', 'P-1', 'L1'),
                $w->assignCall($secondSource, 'P-1', 'L2'),
            );
            $first->assertSuccess();
            $second->assertRefused(ErrorCode::ItemHasLocation);
            Assert::contains('A cikk helye: L1', $second->error['message']);
            Assert::same([1, null, 'L1'], [$w->count('location_assignments'), $w->ownerOf('L2'), $w->assignedTo($item)]);
            Assert::same([5, 0], $w->stock($item, 'N2'));
            $noDeadlock($outcomes);
        });
    }

    foreach (['a standard helyre' => true, 'NEW_PART helyre' => false] as $label => $assigned) {
        $suite->integration("Két dolgozó ugyanazt a cikket {$label} tárolja be: mindkettő sikeres, összeadódik (3.5)", static function (World $w) use ($noDeadlock, $assigned): void {
            $owner = $w->owner('T1');
            $item = $assigned ? $w->stocked($owner, 'P-1', 'L1', 1) : $w->item($owner, 'P-1');
            foreach (['R1' => 'RECEIVING', 'R2' => 'RECEIVING', 'N' => 'NEW_PART'] as $code => $type) {
                $w->location($code, $type);
            }
            $w->receive($owner, $item, 'R1', 5);
            $w->receive($owner, $item, 'R2', 6);
            $target = $assigned ? 'L1' : 'N';
            $outcomes = $w->race(
                $w->call('warehouse_worker', 'putAway', 'R1', 'P-1', 5, $target),
                $w->call('warehouse_worker', 'putAway', 'R2', 'P-1', 6, $target),
            );
            $outcomes[0]->assertSuccess();
            $outcomes[1]->assertSuccess();
            Assert::same([$assigned ? 12 : 11, 0], $w->stock($item, $target));
            $noDeadlock($outcomes);
        });
    }

    $suite->integration('Az utolsó darabot két rendelés közül csak egy foglalhatja le', static function (World $w) use ($noDeadlock): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 1);
        [$first, $second] = $outcomes = $w->race($w->reserveCall($owner, $item, 1), $w->reserveCall($owner, $item, 1));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::InsufficientStock);
        Assert::same([1, 1], $w->stock($item, 'A'));
        $noDeadlock($outcomes);
    });

    $suite->integration('Öt szabadon versengő folyamat közül pontosan egy kapja az utolsó darabot', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 1);
        $calls = $workers = [];
        for ($i = 0; $i < 5; $i++) {
            $calls[$i] = $w->reserveCall($owner, $item, 1);
            $workers[$i] = $w->worker($calls[$i]);
        }
        foreach ($workers as $worker) {
            $worker->go();
        }
        $winners = 0;
        foreach ($workers as $i => $worker) {
            $outcome = $worker->outcome();
            if ($outcome->error === null) {
                $winners++;
                $w->record($calls[$i]);
            } else {
                $outcome->assertRefused(ErrorCode::InsufficientStock);
            }
        }
        Assert::same([1, [1, 1]], [$winners, $w->stock($item, 'A')]);
    });

    $suite->integration('Két áthelyezés igazolása és indítása ellentétes irányban: a felszabaduló hely azonnal cél lehet', static function (World $w) use ($noDeadlock): void {
        [$owner, $item] = $w->example();
        $other = $w->stocked($owner, 'P-2', 'C', 5);
        $task = $w->do('warehouse_manager', 'startTransfer', $item, 'B')->taskId;
        $w->pickUp($task);
        $outcomes = $w->race(
            $w->call('warehouse_worker', 'confirmTransfer', $task, 'A', 'P-1', 'B', true),
            $w->call('warehouse_manager', 'startTransfer', $other, 'A'),
        );
        $outcomes[0]->assertSuccess();
        $outcomes[1]->assertSuccess();
        Assert::same([[40, 30], 'B'], [$w->stock($item, 'B'), $w->assignedTo($item)]);
        $noDeadlock($outcomes);
    });

    foreach (['a zárolás' => true, 'a feloldás' => false] as $label => $blockFirst) {
        $suite->integration("Ellentétes irányú zárolás és feloldás igazolása az első zár után ütközve, {$label} az első: nincs deadlock", static function (World $w) use ($blockFirst, $noDeadlock): void {
            [, $item] = $w->example();
            $start = static fn (int $n): int => $w->do(
                'trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, $n, 'Z', StockStatus::Damaged,
            )->taskId;
            $w->do('warehouse_worker', 'confirmBlock', $start(5), 'Z');
            $calls = [
                $w->call('warehouse_worker', 'confirmBlock', $start(2), 'Z'),
                $w->call('warehouse_worker', 'confirmUnblock', $w->do(
                    'trouble_shooter', 'startUnblock', 'Z', 'P-1', StockStatus::Damaged, 4,
                )->taskId, 'A'),
            ];
            $calls = $blockFirst ? $calls : array_reverse($calls);
            $outcomes = $w->race($calls[0], $calls[1], 'FROM locations WHERE id = :id FOR UPDATE');
            $outcomes[0]->assertSuccess();
            $outcomes[1]->assertSuccess();
            Assert::same([[37, 30], [3, 0]], [$w->stock($item, 'A'), $w->stock($item, 'Z', 'DAMAGED')]);
            $noDeadlock($outcomes);
        });
    }

    foreach (['a jelzés' => true, 'az áthelyezés' => false] as $label => $reportFirst) {
        $suite->integration("Jelzés és áthelyezés-indítás versenye, {$label} az első: csak az első sikerül", static function (World $w) use ($reportFirst, $noDeadlock): void {
            [, $item] = $w->example();
            $calls = [
                $w->call('warehouse_worker', 'reportNoFit', 'R', 'P-1', 60),
                $w->call('warehouse_manager', 'startTransfer', $item, 'B'),
            ];
            $calls = $reportFirst ? $calls : array_reverse($calls);
            [$first, $second] = $outcomes = $w->race($calls[0], $calls[1]);
            $first->assertSuccess();
            $second->assertRefused($reportFirst ? ErrorCode::ItemHasNoFitReport : ErrorCode::ItemInTransfer);
            Assert::same(1, $w->count('no_fit_reports') + $w->count('transfer_tasks'));
            $noDeadlock($outcomes);
        });
    }

    foreach (['a kijelölés' => true, 'az áthelyezés' => false] as $label => $assignFirst) {
        $suite->integration("AC-20 Helykijelölés és áthelyezés-indítás ugyanarra a szabad helyre, {$label} az első", static function (World $w) use ($assignFirst, $noDeadlock): void {
            [$owner, $item] = $w->example();
            $w->atNewPart($owner, $w->item($owner, 'P-2'), 'N', 5);
            $calls = [
                $w->assignCall('N', 'P-2', 'B'),
                $w->call('warehouse_manager', 'startTransfer', $item, 'B'),
            ];
            $calls = $assignFirst ? $calls : array_reverse($calls);
            [$first, $second] = $outcomes = $w->race($calls[0], $calls[1]);
            $first->assertSuccess();
            $second->assertRefused(ErrorCode::LocationNotFree);
            $noDeadlock($outcomes);
        });
    }

    $suite->integration('Két igazolás ugyanarra az áthelyezésre: a második elutasítva (3.5)', static function (World $w): void {
        [, $item] = $w->example();
        $task = $w->do('warehouse_manager', 'startTransfer', $item, 'B')->taskId;
        $w->pickUp($task);
        $confirm = static fn (): Call => $w->call('warehouse_worker', 'confirmTransfer', $task, 'A', 'P-1', 'B', true);
        [$first, $second] = $w->race($confirm(), $confirm());
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::TaskClosed);
        Assert::same(1, $w->count('stock_operations', "movement_type = 'TRANSFER'"));
    });

    $suite->integration('AC-09 Azonos kérésazonosító egyszerre: egy könyvelés, azonos eredmény', static function (World $w): void {
        [, $item] = $w->example();
        $call = $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 10, 'A');
        [$first, $second] = $w->race($call, $call);
        $first->assertSuccess();
        $second->assertSuccess();
        Assert::same($first->result->toArray(), $second->result->toArray());
        Assert::same([50, 30], $w->stock($item, 'A'));
    });

    $suite->integration('AC-09 Azonos kérésazonosító egyszerre, az első visszagördül: a második hajtódik végre', static function (World $w): void {
        [, $item] = $w->example();
        $call = $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 10, 'A');
        [$first, $second] = $w->race($call, $call, firstFails: true);
        Assert::same(InjectedFault::class, $first->error['class']);
        $second->assertSuccess();
        Assert::same([50, 30], $w->stock($item, 'A'));
    });

    $phasedOut = static function (World $w): array {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('R', 'RECEIVING');
        $w->do('admin', 'changeStatus', $item, ItemStatus::PhasingOut);

        return [$owner, $item, $w->call('admin', 'changeStatus', $item, ItemStatus::Discontinued)];
    };

    $suite->integration('AC-28 Kivezetés és átvétel versenye, az átvétel az első: a kivezetés elutasítva', static function (World $w) use ($phasedOut): void {
        [$owner, $item, $discontinue] = $phasedOut($w);
        [$first, $second] = $w->race($w->receiveCall($owner, $item, 'R', 5), $discontinue);
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::ItemNotClosable);
        Assert::same([5, 0], $w->stock($item, 'R'));
    });

    $suite->integration('AC-31 Kivezetés és nem avizált tétel felvételének versenye, a kivezetés az első: az áru ON_HOLD', static function (World $w) use ($phasedOut, $noDeadlock): void {
        [$owner, $item, $discontinue] = $phasedOut($w);
        $package = $w->package($owner, []);
        [$first, $second] = $outcomes = $w->race($discontinue, $w->call('trouble_shooter', 'addLine', $package, 'P-1'));
        $first->assertSuccess();
        $second->assertSuccess();
        $noDeadlock($outcomes);
        $w->do('warehouse_worker', 'receive', $package, 'P-1', 'R', 5);
        Assert::same([null, [5, 0]], [$w->stock($item, 'R'), $w->stock($item, 'R', 'ON_HOLD')]);
    });

    $suite->integration('AC-54 Kivezetés és nem avizált tétel felvételének versenye, a felvétel az első: a kivezetés elutasítva', static function (World $w) use ($phasedOut): void {
        [$owner, , $discontinue] = $phasedOut($w);
        $package = $w->package($owner, []);
        [$first, $second] = $w->race($w->call('trouble_shooter', 'addLine', $package, 'P-1'), $discontinue);
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::ItemNotClosable);
    });

    $suite->integration('Leltárzár mozgatás közben: a zárra váró betárolás a friss COUNTING állapotot látja', static function (World $w): void {
        $w->example();
        $worker = $w->worker($w->call('warehouse_worker', 'putAway', 'R', 'P-1', 10, 'A'));
        // A leltármodul még hiányzik, a zárolását a teszt saját tranzakciója helyettesíti.
        $control = $w->environment->control;
        $control->beginTransaction();
        $control->exec("UPDATE locations SET status = 'COUNTING' WHERE barcode = 'A'");
        $worker->go();
        $worker->waitUntilBlocked($control);
        $control->commit();
        $worker->outcome()->assertRefused(ErrorCode::LocationStatusNotAllowed);
    });

    $suite->integration('Tartós zár: három 1205-ös próbálkozás után BUSY_TRY_AGAIN, könyvelés nélkül; később ismételhető', static function (World $w): void {
        [, $item] = $w->example();
        $call = $w->call('warehouse_worker', 'putAway', 'R', 'P-1', 10, 'A');
        $before = $w->snapshot();
        $worker = $w->worker($call);
        $control = $w->environment->control;
        $control->beginTransaction();
        $control->query("SELECT id FROM locations WHERE barcode = 'A' FOR UPDATE")->fetchAll();
        $worker->go();
        $outcome = $worker->outcome();
        $control->rollBack();
        $outcome->assertRefused(ErrorCode::Busy);
        Assert::same([1205, 1205, 1205], $outcome->databaseErrors);
        $w->assertUnchanged($before, 'A sikertelen kérés nyomot hagyott');
        $w->run($call);
        Assert::same([50, 30], $w->stock($item, 'A'));
    });

    $suite->integration('Valódi 1213-as deadlock után a teljes tranzakció ismétlődik, és egyszer könyvel', static function (World $w): void {
        [, $item] = $w->example();
        Assert::true($w->locations['R'] < $w->locations['A'], 'A kód az R helyet zárolja előbb.');
        $worker = $w->worker($w->call('warehouse_worker', 'putAway', 'R', 'P-1', 10, 'A'));
        $control = $w->environment->control;
        $control->beginTransaction();
        // A nagyobb módosítás miatt a szerver nem ezt, hanem a betárolás tranzakcióját áldozza fel.
        for ($i = 0; $i < 50; $i++) {
            $control->exec("INSERT INTO owners (code, name) VALUES ('SULY-{$i}', 'x')");
        }
        $control->exec("UPDATE locations SET owner_id = owner_id WHERE barcode = 'A'");
        $control->query("SELECT id FROM locations WHERE barcode = 'A' FOR UPDATE")->fetchAll();
        $worker->go();
        $worker->waitUntilBlocked($control);
        $control->query("SELECT id FROM locations WHERE barcode = 'R' FOR UPDATE")->fetchAll();
        $control->rollBack();

        $outcome = $worker->outcome();
        $outcome->assertSuccess();
        Assert::same([1213], $outcome->databaseErrors);
        Assert::same([50, 30], $w->stock($item, 'A'));
        Assert::same(1, $w->count('stock_operations', "movement_type = 'PUTAWAY' AND quantity = 10"));
    });

    $suite->integration('Több cikk foglalása fordított sorrendben: nincs deadlock, egyik rendelés sem részleges', static function (World $w) use ($noDeadlock): void {
        [$owner, $item] = $w->example();
        $other = $w->stocked($owner, 'P-2', 'D', 10);
        $reserve = static fn (int ...$items): Call => $w->call(
            'order', 'reserve', $owner, new Reference('ORDER', 1),
            array_map(static fn (int $id): ReservationLine => new ReservationLine($id, 6), $items),
        );
        [$first, $second] = $outcomes = $w->race(
            $reserve($item, $other), $reserve($other, $item), 'FROM locations WHERE id = :id FOR UPDATE',
        );
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::InsufficientStock);
        Assert::same([[40, 36], [10, 6]], [$w->stock($item, 'A'), $w->stock($other, 'D')]);
        $noDeadlock($outcomes);
    });
};
