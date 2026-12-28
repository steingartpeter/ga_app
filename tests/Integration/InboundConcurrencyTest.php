<?php

declare(strict_types=1);

use App\Domain\Inbound\ManualPackage;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Call;
use Tests\Support\Inbox;
use Tests\Support\Suite;
use Tests\Support\World;

/* A beérkeztetés versenyhelyzetei külön PHP-folyamatokkal (spec-02, 3.8). */
return static function (Suite $suite): void {
    $noDeadlock = static function (array $outcomes): void {
        foreach ($outcomes as $outcome) {
            Assert::same([], $outcome->databaseErrors, 'A zárolási sorrend miatt nem lehet deadlock vagy időtúllépés');
        }
    };
    $package = static function (World $w, bool $arrived = true): int {
        $owner = $w->owner('T1');
        $w->location('N1', 'NEW_PART');
        $w->location('N2', 'NEW_PART');

        return $w->package($owner, [[$w->item($owner, 'P-1'), 100]], $arrived);
    };
    $receive = static fn (World $w, int $id, int $quantity, string $location = 'N1', bool $confirmed = false): Call
        => $w->call('warehouse_worker', 'receive', $id, 'P-1', $location, $quantity, StockStatus::Available, $confirmed);
    $finish = static fn (World $w, int $id): Call => $w->call('warehouse_worker', 'finishReceiving', $w->shipmentOf($id));
    $done = static fn (World $w, int $id): Call => $w->call('warehouse_worker', 'finishPackage', $id);

    foreach (['azonos' => 'N1', 'eltérő' => 'N2'] as $label => $location) {
        $suite->integration("AC-63 Két dolgozó egyszerre 60-60 darabot igazol {$label} helyre: a második megerősítést kér", static function (World $w) use ($package, $receive, $location, $noDeadlock): void {
            $id = $package($w);
            [$first, $second] = $outcomes = $w->race($receive($w, $id, 60), $receive($w, $id, 60, $location));
            $first->assertSuccess();
            $second->assertRefused(ErrorCode::SurplusNotConfirmed);
            Assert::same([60], $w->received($id));
            $w->run($receive($w, $id, 60, $location, true));
            Assert::same([120], $w->received($id));
            $noDeadlock($outcomes);
        });
    }

    $suite->integration('AC-165 Könyvelés és készre jelentés egyszerre, a könyvelés az első: beleszámít, a kolli kész', static function (World $w) use ($package, $receive, $finish, $done, $noDeadlock): void {
        $id = $package($w);
        $outcomes = $w->race($receive($w, $id, 100), $done($w, $id));
        array_walk($outcomes, static fn ($outcome) => $outcome->assertSuccess());
        $w->run($finish($w, $id));
        Assert::same([[100], 'CLOSED'], [$w->received($id), $w->noticeStatus($w->noticeOf($id))]);
        $noDeadlock($outcomes);
    });

    $suite->integration('AC-165 Könyvelés és készre jelentés egyszerre, a készre jelentés az első: nincs készlethatás', static function (World $w) use ($package, $receive, $done, $noDeadlock): void {
        $id = $package($w);
        [$first, $second] = $outcomes = $w->race($done($w, $id), $receive($w, $id, 100));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::PackageDone);
        Assert::same([0, [0], null], [$w->count('stock_movements'), $w->received($id), $w->ownerOf('N1')]);
        $noDeadlock($outcomes);
    });

    $suite->integration('AC-160 Újranyitás és könyvelés egyszerre: a zárra váró könyvelés már az újranyitott kollit látja', static function (World $w) use ($package, $receive, $done, $noDeadlock): void {
        $id = $package($w);
        $w->run($done($w, $id));
        [$first, $second] = $outcomes = $w->race($w->call('warehouse_worker', 'reopenPackage', $id), $receive($w, $id, 5));
        $first->assertSuccess();
        $second->assertSuccess();
        Assert::same([5], $w->received($id));
        $noDeadlock($outcomes);
    });

    $suite->integration('AC-160 Ugyanazt a kollit ketten egyszerre jelentik késznek: a második elutasítva', static function (World $w) use ($package, $done, $noDeadlock): void {
        $id = $package($w);
        [$first, $second] = $outcomes = $w->race($done($w, $id), $done($w, $id));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::PackageDone);
        $noDeadlock($outcomes);
    });

    foreach (['a jelzés' => true, 'a készre jelentés' => false] as $label => $reportFirst) {
        $suite->integration("AC-161 „Nem fér el” jelzés és készre jelentés egyszerre, {$label} az első: a második elutasítva", static function (World $w) use ($reportFirst, $done, $noDeadlock): void {
            $w->example();
            $calls = [$w->call('warehouse_worker', 'reportNoFit', $w->openPackage, 'P-1', 60), $done($w, $w->openPackage)];
            [$first, $second] = $outcomes = $w->race(...($reportFirst ? $calls : array_reverse($calls)));
            $first->assertSuccess();
            $second->assertRefused($reportFirst ? ErrorCode::PackageHasOpenNoFit : ErrorCode::PackageDone);
            $noDeadlock($outcomes);
        });
    }

    foreach (['az újranyitás' => true, 'a befejezés' => false] as $label => $reopenFirst) {
        $suite->integration("AC-162 Kolli újranyitása és az átvétel befejezése egyszerre, {$label} az első: a második elutasítva", static function (World $w) use ($package, $done, $finish, $reopenFirst, $noDeadlock): void {
            $id = $package($w);
            $w->run($done($w, $id));
            $calls = [$w->call('warehouse_worker', 'reopenPackage', $id), $finish($w, $id)];
            [$first, $second] = $outcomes = $w->race(...($reopenFirst ? $calls : array_reverse($calls)));
            $first->assertSuccess();
            $second->assertRefused($reopenFirst ? ErrorCode::PackagesNotDone : ErrorCode::NoticeStatusNotAllowed);
            Assert::same($reopenFirst ? 'RECEIVING' : 'DISCREPANCY', $w->noticeStatus($w->noticeOf($id)));
            $noDeadlock($outcomes);
        });
    }

    foreach (['a készre jelentés' => true, 'a befejezés' => false] as $label => $doneFirst) {
        $suite->integration("AC-73 Kolli készre jelentése és az átvétel befejezése egyszerre, {$label} az első", static function (World $w) use ($package, $done, $finish, $doneFirst, $noDeadlock): void {
            $id = $package($w);
            $calls = [$done($w, $id), $finish($w, $id)];
            [$first, $second] = $outcomes = $w->race(...($doneFirst ? $calls : [...array_reverse($calls), "WHERE status = 'ARRIVED'"]));
            $doneFirst ? $first->assertSuccess() : $first->assertRefused(ErrorCode::PackagesNotDone);
            $second->assertSuccess();
            Assert::same($doneFirst ? 'DISCREPANCY' : 'RECEIVING', $w->noticeStatus($w->noticeOf($id)));
            $noDeadlock($outcomes);
        });
    }

    $suite->integration('Két befejezés egyszerre: az első nyer, egyetlen visszajelzés készül', static function (World $w) use ($package, $receive, $finish, $done): void {
        $id = $package($w);
        $w->run($receive($w, $id, 100));
        $w->run($done($w, $id));
        [$first, $second] = $w->race($finish($w, $id), $finish($w, $id));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::NoticeStatusNotAllowed);
        Assert::same(1, $w->count('outbox_messages'));
    });

    $suite->integration('Két eltéréslezárás egyszerre: az első nyer, egyetlen visszajelzés készül', static function (World $w) use ($package): void {
        $id = $package($w);
        $w->finishShipment($w->shipmentOf($id));
        $close = static fn (string $role): Call => $w->call($role, 'closeDiscrepancy', $w->noticeOf($id), 'Hiányzik');
        [$first, $second] = $w->race($close('warehouse_manager'), $close('trouble_shooter'));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::NoticeStatusNotAllowed);
        Assert::same(1, $w->count('outbox_messages'));
    });

    foreach (['a visszavonás' => true, 'az átvétel' => false] as $label => $cancelFirst) {
        $suite->integration("AC-49 Visszavonás és első kolliátvétel egyszerre, {$label} az első: a második elutasítva", static function (World $w) use ($package, $cancelFirst, $noDeadlock): void {
            $id = $package($w, false);
            $calls = [
                $w->call('warehouse_manager', 'cancelShipment', $w->shipmentOf($id), 'Tévesen küldött'),
                $w->arriveCall($w->shipmentOf($id), 'K-1'),
            ];
            $calls = $cancelFirst ? $calls : array_reverse($calls);
            [$first, $second] = $outcomes = $w->race($calls[0], $calls[1]);
            $first->assertSuccess();
            $second->assertRefused(ErrorCode::NoticeStatusNotAllowed);
            Assert::same($cancelFirst ? 'CANCELLED' : 'RECEIVING', $w->noticeStatus($w->noticeOf($id)));
            $noDeadlock($outcomes);
        });
    }

    $suite->integration('Ugyanazt a kollit ketten egyszerre olvassák be: a második elutasítva', static function (World $w) use ($package): void {
        $id = $package($w, false);
        $arrive = static fn (): Call => $w->arriveCall($w->shipmentOf($id), 'K-1');
        [$first, $second] = $w->race($arrive(), $arrive());
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::PackageAlreadyArrived);
    });

    $suite->integration('Beolvasás visszavonása és készletre vétel egyszerre: a második elutasítva, bármelyik az első', static function (World $w) use ($package, $receive): void {
        $id = $package($w);
        $undo = static fn (): Call => $w->call('warehouse_worker', 'undoArrival', $id);
        [$first, $second] = $w->race($undo(), $receive($w, $id, 5));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::PackageNotArrived);
        $w->arrive($w->shipmentOf($id), 'K-1');
        [$first, $second] = $w->race($receive($w, $id, 5), $undo());
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::PackageHasReceipts);
    });

    foreach (['a visszavonás' => true, 'az átvétel' => false] as $label => $undoFirst) {
        $suite->integration("AC-89 Utolsó kolli visszavonása és másik kolli átvétele egyszerre, {$label} az első: az avizó RECEIVING", static function (World $w) use ($package, $undoFirst, $noDeadlock): void {
            $id = $package($w);
            $w->do('trouble_shooter', 'addPackage', $w->noticeOf($id), new ManualPackage('K-9', ['P-1']));
            $calls = [
                $w->call('warehouse_worker', 'undoArrival', $id),
                $w->arriveCall($w->shipmentOf($id), 'K-9'),
            ];
            [$first, $second] = $outcomes = $w->race(...($undoFirst ? $calls : array_reverse($calls)));
            $first->assertSuccess();
            $second->assertSuccess();
            Assert::same('RECEIVING', $w->noticeStatus($w->noticeOf($id)));
            $noDeadlock($outcomes);
        });
    }

    foreach (['a visszavonás' => true, 'a társtulajdonos kollija' => false] as $label => $undoFirst) {
        $suite->integration("AC-89 Közös kamion: visszavonás és a másik tulajdonos kollijának átvétele egyszerre, {$label} az első", static function (World $w) use ($undoFirst, $noDeadlock): void {
            $w->inbox()->example();
            $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments'));
            $w->inbox()->run();
            [$id] = $w->column("SELECT id FROM inbound_packages WHERE package_number = '70001'");
            $shipment = $w->shipmentOf($id);
            $w->arrive($shipment, '70001');
            $calls = [
                $w->call('warehouse_worker', 'undoArrival', $id),
                $w->arriveCall($shipment, '70002'),
            ];
            [$first, $second] = $outcomes = $w->race(...($undoFirst ? $calls : array_reverse($calls)));
            $first->assertSuccess();
            $second->assertSuccess();
            Assert::same(['RECEIVING', 'RECEIVING'], $w->column('SELECT status FROM inbound_notices WHERE shipment_id = ? ORDER BY id', [$shipment]));
            $noDeadlock($outcomes);
        });
    }

    foreach (['finishReceiving', 'reportUnknownGoods'] as $method) {
        foreach ([true, false] as $undoFirst) {
            $label = $undoFirst ? 'a visszavonás az első' : 'a visszavonás a második';
            $suite->integration("AC-89 Utolsó kolli visszavonása és {$method} egyszerre, {$label}", static function (World $w) use ($package, $method, $undoFirst, $noDeadlock): void {
                $id = $package($w);
                $other = $method === 'finishReceiving'
                    ? $w->call('warehouse_worker', $method, $w->shipmentOf($id))
                    : $w->call('warehouse_worker', $method, $w->noticeOf($id), 'Doboz', 1);
                $undo = $w->call('warehouse_worker', 'undoArrival', $id);
                [$first, $second] = $outcomes = $w->race(
                    ...($undoFirst ? [$undo, $other] : [$other, $undo]),
                    // Az elutasított befejezés nem ér el a tranzakció végéig: a nyitott kollik keresése után áll meg.
                    ...(!$undoFirst && $method === 'finishReceiving' ? ["WHERE status = 'ARRIVED'"] : []),
                );
                if ($undoFirst) {
                    $first->assertSuccess();
                    $second->assertRefused(ErrorCode::NoticeStatusNotAllowed);
                } else {
                    // Kipakolásra váró kollival az átvétel nem fejezhető be, az ismeretlen áru jelezhető.
                    $method === 'finishReceiving' ? $first->assertRefused(ErrorCode::PackagesNotDone) : $first->assertSuccess();
                    $second->assertSuccess();
                }
                $expected = $undoFirst || $method === 'finishReceiving' ? 'ANNOUNCED' : 'RECEIVING';
                Assert::same($expected, $w->noticeStatus($w->noticeOf($id)));
                $noDeadlock($outcomes);
            });
        }
    }

    $suite->integration('Két javítás ugyanarra az átvételre egyszerre: a második elutasítva', static function (World $w) use ($package, $receive, $noDeadlock): void {
        $id = $package($w);
        $receipt = $w->run($receive($w, $id, 100))->receiptId;
        $correct = static fn (int $quantity): Call => $w->call('trouble_shooter', 'correctReceipt', $receipt, $quantity, 'Elszámolás');
        [$first, $second] = $outcomes = $w->race($correct(90), $correct(80));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::ReceiptNotValid);
        Assert::same([[90], 1], [$w->received($id), $w->count('stock_operations', "movement_type = 'REVERSAL'")]);
        $noDeadlock($outcomes);
    });

    $suite->integration('Javítás és a standard hely kijelölése egyszerre: a javítás a friss készletet látja, és leltárkérés készül', static function (World $w) use ($package, $receive, $noDeadlock): void {
        $id = $package($w);
        $w->location('A');
        $receipt = $w->run($receive($w, $id, 100))->receiptId;
        [$first, $second] = $outcomes = $w->race(
            $w->assignCall('N1', 'P-1', 'A'),
            $w->call('trouble_shooter', 'correctReceipt', $receipt, 90, 'Elszámolás', 'A'),
        );
        $first->assertSuccess();
        $second->assertSuccess();
        Assert::same([1, 0], [$w->count('count_requests'), $w->count('stock_operations', "movement_type = 'REVERSAL'")]);
        $noDeadlock($outcomes);
    });

    $suite->integration('Két kézi szállítmány azonos azonosítóval egyszerre: csak az egyik jön létre', static function (World $w): void {
        $owner = $w->owner('T1');
        $create = static fn (string $invoice): Call => $w->call(
            'warehouse_manager', 'createManualShipment', $owner, 'KEZI-1', [new ManualPackage('K', [], $invoice)],
        );
        [$first, $second] = $w->race($create('SZ-1'), $create('SZ-2'));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::ShipmentExists);
        Assert::same([1, 1, 1], [$w->count('inbound_shipments'), $w->count('inbound_notices'), $w->count('inbound_invoices')]);
    });

    $suite->integration('AC-64 Azonos kérésazonosító egyszerre: egy átvétel, azonos eredmény', static function (World $w) use ($package, $receive): void {
        $id = $package($w);
        $call = $receive($w, $id, 60);
        [$first, $second] = $w->race($call, $call);
        $first->assertSuccess();
        $second->assertSuccess();
        Assert::same($first->result->toArray(), $second->result->toArray());
        Assert::same([60], $w->received($id));
    });
};
