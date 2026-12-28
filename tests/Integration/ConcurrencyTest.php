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
            $w->location('N', 'NEW_PART');
            $target = $assigned ? 'L1' : 'N';
            $outcomes = $w->race($w->receiveCall($owner, $item, $target, 5), $w->receiveCall($owner, $item, $target, 6));
            $outcomes[0]->assertSuccess();
            $outcomes[1]->assertSuccess();
            Assert::same([$assigned ? 12 : 11, 0], $w->stock($item, $target));
            $noDeadlock($outcomes);
        });
    }

    $suite->integration('AC-05 Új cikk első könyvelése és a standard hely kijelölése egyszerre: a zárolás után az új helyet várja', static function (World $w) use ($noDeadlock): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('L1');
        $w->atNewPart($owner, $item, 'N', 5);
        [$first, $second] = $outcomes = $w->race($w->assignCall('N', 'P-1', 'L1'), $receive = $w->receiveCall($owner, $item, 'N', 3));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::WrongLocation);
        Assert::contains('A cikk helye: L1', $second->error['message']);
        Assert::same([[5, 0], null], [$w->stock($item, 'L1'), $w->stock($item, 'N')]);
        $w->do('warehouse_worker', 'receive', $receive->arguments[0], 'P-1', 'L1', 3);
        Assert::same([8, 0], $w->stock($item, 'L1'));
        $noDeadlock($outcomes);
    });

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
                $w->call('warehouse_worker', 'reportNoFit', $w->openPackage, 'P-1', 60),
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

    /** P-1 üres standard helye A, a Z helyen 5 sérült darabja, nyitott jelzéssel; B szabad. @return array{int, int, int} tulajdonos, cikk, jelzés */
    $emptyStandard = static function (World $w, ?callable $beforeReport = null): array {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 5);
        $w->location('B');
        $w->location('Z', 'BLOCKED');
        $block = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged)->taskId;
        $w->do('warehouse_worker', 'confirmBlock', $block, 'Z');
        $beforeReport === null || $beforeReport();
        $report = $w->do('warehouse_worker', 'reportNoFit', $w->package($owner, [[$item, 9]]), 'P-1', 9)->reportId;

        return [$owner, $item, $report];
    };
    // Az elutasított első művelet a cikk zárolása után áll meg, mert a tranzakció végéig nem jut el.
    $itemLocked = 'FROM items WHERE id = :id FOR UPDATE';

    foreach (['a rendezés' => true, 'a másik művelet' => false] as $label => $resolveFirst) {
        $suite->integration("AC-26 Azonnali összerendelés-váltás és másik cikk kijelölése ugyanarra a helyre, {$label} az első: egy nyer", static function (World $w) use ($emptyStandard, $resolveFirst, $noDeadlock): void {
            [$owner, $item, $report] = $emptyStandard($w);
            $other = $w->item($owner, 'P-2');
            $w->atNewPart($owner, $other, 'N', 7);
            $calls = [$w->call('trouble_shooter', 'resolveNoFit', $report, 'B'), $w->assignCall('N', 'P-2', 'B')];
            [$first, $second] = $outcomes = $w->race(...($resolveFirst ? $calls : array_reverse($calls)));
            $first->assertSuccess();
            $second->assertRefused(ErrorCode::LocationNotFree);
            Assert::same(
                $resolveFirst ? ['B', null, null, 'RESOLVED', [7, 0]] : ['A', 'B', $owner, 'OPEN', null],
                [$w->assignedTo($item), $w->assignedTo($other), $w->ownerOf('A'), $w->reportStatus($report), $w->stock($other, 'N')],
            );
            $noDeadlock($outcomes);
        });

        $suite->integration("AC-26 Azonnali összerendelés-váltás és a cikk zárolt árujának feloldása, {$label} az első", static function (World $w) use ($emptyStandard, $resolveFirst, $itemLocked, $noDeadlock): void {
            [, $item, $report] = $emptyStandard($w);
            $resolve = $w->call('trouble_shooter', 'resolveNoFit', $report, 'B');
            $unblock = $w->call('trouble_shooter', 'startUnblock', 'Z', 'P-1', StockStatus::Damaged, 4);
            $outcomes = $resolveFirst ? $w->race($resolve, $unblock) : array_reverse($w->race($unblock, $resolve, $itemLocked));
            $outcomes[0]->assertSuccess();
            // A jelzés lezárása után indított feloldás már az új helyre tart; előtte a nyitott jelzés tiltja.
            $resolveFirst ? $outcomes[1]->assertSuccess() : $outcomes[1]->assertRefused(ErrorCode::ItemHasNoFitReport);
            Assert::same(['B', 'RESOLVED', [5, $resolveFirst ? 4 : 0]], [$w->assignedTo($item), $w->reportStatus($report), $w->stock($item, 'Z', 'DAMAGED')]);
            Assert::same(
                $resolveFirst ? [$w->locations['B']] : [],
                $w->column("SELECT target_location_id FROM transfer_tasks WHERE task_type = 'UNBLOCK'"),
            );
            $noDeadlock($outcomes);
        });

        $suite->integration("AC-26 Rendezés és a jelzés előtt indított feloldás igazolása, {$label} az első: egyik sem könyvel", static function (World $w) use ($emptyStandard, $resolveFirst, $itemLocked, $noDeadlock): void {
            $task = 0;
            [, $item, $report] = $emptyStandard($w, static function () use ($w, &$task): void {
                $task = $w->do('trouble_shooter', 'startUnblock', 'Z', 'P-1', StockStatus::Damaged, 4)->taskId;
            });
            $calls = [$w->call('trouble_shooter', 'resolveNoFit', $report, 'B'), $w->call('warehouse_worker', 'confirmUnblock', $task, 'A')];
            $before = $w->snapshot();
            $outcomes = $resolveFirst
                ? $w->race($calls[0], $calls[1], $itemLocked)
                : array_reverse($w->race($calls[1], $calls[0], $itemLocked));
            $outcomes[0]->assertRefused(ErrorCode::OpenTaskOnLocation);
            $outcomes[1]->assertRefused(ErrorCode::ItemHasNoFitReport);
            $w->assertUnchanged($before, 'Az elutasított műveletek változást hagytak');
            $noDeadlock($outcomes);
            // A holtpontból a feloldás lemondása vezet ki, amelyet a jelzés nem tilt.
            $w->do('trouble_shooter', 'cancelBlocking', $task);
            $w->run($calls[0]->withNewRequestId());
            Assert::same(['B', [5, 0]], [$w->assignedTo($item), $w->stock($item, 'Z', 'DAMAGED')]);
        });
    }

    $suite->integration('Két cikk keresztbe mutató nyitott feladatokkal: a valódi deadlock után ismétlés, hibás könyvelés nélkül', static function (World $w) use ($itemLocked): void {
        $owner = $w->owner('T1');
        $items = [$w->stocked($owner, 'P-1', 'A', 10), $w->stocked($owner, 'P-2', 'C', 10)];
        $w->location('Z1', 'BLOCKED');
        $w->location('Z2', 'BLOCKED');
        $block = static fn (string $from, string $number, string $to): Call
            => $w->call('trouble_shooter', 'startBlock', $from, $number, StockStatus::Available, 2, $to, StockStatus::Damaged);
        // Mindkét cikk feladata arra a helyre tart, ahová a másik cikk most zárolna.
        $w->run($block('A', 'P-1', 'Z1'));
        $w->run($block('C', 'P-2', 'Z2'));
        $before = $w->snapshot();
        $workers = [$w->worker($block('A', 'P-1', 'Z2'), $itemLocked), $w->worker($block('C', 'P-2', 'Z1'), $itemLocked)];
        foreach ($workers as $worker) {
            $worker->go();
            $worker->waitUntilPaused();
        }
        // Mindkettő a saját cikke feladatát zárolja, és a másikéra vár.
        $workers[0]->go();
        $workers[0]->waitUntilBlocked($w->environment->control);
        $workers[1]->go();
        $outcomes = [$workers[0]->outcome(), $workers[1]->outcome()];
        foreach ($outcomes as $outcome) {
            $outcome->assertRefused(ErrorCode::LocationHasOtherItem);
        }
        Assert::same([1213], array_merge($outcomes[0]->databaseErrors, $outcomes[1]->databaseErrors), 'A deadlock egyszer, az egyik oldalon jelentkezik.');
        $w->assertUnchanged($before, 'A deadlock vagy az ismétlés könyvelést hagyott');
        Assert::same([[10, 2], [10, 2]], [$w->stock($items[0], 'A'), $w->stock($items[1], 'C')]);
    });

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
        $call = $w->unpackCall(10);
        [$first, $second] = $w->race($call, $call);
        $first->assertSuccess();
        $second->assertSuccess();
        Assert::same($first->result->toArray(), $second->result->toArray());
        Assert::same([50, 30], $w->stock($item, 'A'));
    });

    $suite->integration('AC-09 Azonos kérésazonosító egyszerre, az első visszagördül: a második hajtódik végre', static function (World $w): void {
        [, $item] = $w->example();
        $call = $w->unpackCall(10);
        [$first, $second] = $w->race($call, $call, firstFails: true);
        Assert::same(InjectedFault::class, $first->error['class']);
        $second->assertSuccess();
        Assert::same([50, 30], $w->stock($item, 'A'));
    });

    $phasedOut = static function (World $w): array {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('N', 'NEW_PART');
        $w->location('Z', 'BLOCKED');
        $w->do('admin', 'changeStatus', $item, ItemStatus::PhasingOut);

        return [$owner, $item, $w->call('admin', 'changeStatus', $item, ItemStatus::Discontinued)];
    };

    $suite->integration('AC-28 Kivezetés és átvétel versenye, az átvétel az első: a kivezetés elutasítva', static function (World $w) use ($phasedOut): void {
        [$owner, $item, $discontinue] = $phasedOut($w);
        [$first, $second] = $w->race($w->receiveCall($owner, $item, 'N', 5), $discontinue);
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::ItemNotClosable);
        Assert::same([5, 0], $w->stock($item, 'N'));
    });

    $suite->integration('AC-31 Kivezetés és nem avizált tétel felvételének versenye, a kivezetés az első: az áru ON_HOLD', static function (World $w) use ($phasedOut, $noDeadlock): void {
        [$owner, $item, $discontinue] = $phasedOut($w);
        $package = $w->package($owner, []);
        [$first, $second] = $outcomes = $w->race($discontinue, $w->call('trouble_shooter', 'addLine', $package, 'P-1'));
        $first->assertSuccess();
        $second->assertSuccess();
        $noDeadlock($outcomes);
        $w->do('warehouse_worker', 'receive', $package, 'P-1', 'Z', 5);
        Assert::same([null, [5, 0]], [$w->stock($item, 'Z'), $w->stock($item, 'Z', 'ON_HOLD')]);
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
        $worker = $w->worker($w->unpackCall(10));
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
        $call = $w->unpackCall(10);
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
        Assert::true($w->locations['A'] < $w->locations['B'], 'A kód az A helyet zárolja előbb.');
        $task = $w->do('warehouse_manager', 'startTransfer', $item, 'B')->taskId;
        $w->pickUp($task);
        $worker = $w->worker($w->call('warehouse_worker', 'confirmTransfer', $task, 'A', 'P-1', 'B', true));
        $control = $w->environment->control;
        $control->beginTransaction();
        // A nagyobb módosítás miatt a szerver nem ezt, hanem az igazolás tranzakcióját áldozza fel.
        for ($i = 0; $i < 50; $i++) {
            $control->exec("INSERT INTO owners (code, name) VALUES ('SULY-{$i}', 'x')");
        }
        $control->exec("UPDATE locations SET owner_id = owner_id WHERE barcode = 'B'");
        $control->query("SELECT id FROM locations WHERE barcode = 'B' FOR UPDATE")->fetchAll();
        $worker->go();
        $worker->waitUntilBlocked($control);
        $control->query("SELECT id FROM locations WHERE barcode = 'A' FOR UPDATE")->fetchAll();
        $control->rollBack();

        $outcome = $worker->outcome();
        $outcome->assertSuccess();
        Assert::same([1213], $outcome->databaseErrors);
        Assert::same([40, 30], $w->stock($item, 'B'));
        Assert::same(1, $w->count('stock_operations', "movement_type = 'TRANSFER'"));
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
