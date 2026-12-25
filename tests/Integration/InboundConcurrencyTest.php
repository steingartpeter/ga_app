<?php

declare(strict_types=1);

use App\Domain\Inbound\ManualPackage;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Call;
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
        $w->location('R1', 'RECEIVING');
        $w->location('R2', 'RECEIVING');

        return $w->package($owner, [[$w->item($owner, 'P-1'), 100]], $arrived);
    };
    $receive = static fn (World $w, int $id, int $quantity, string $location = 'R1', bool $confirmed = false): Call
        => $w->call('warehouse_worker', 'receive', $id, 'P-1', $location, $quantity, StockStatus::Available, $confirmed);
    $finish = static fn (World $w, int $id): Call => $w->call('warehouse_worker', 'finishReceiving', $w->shipmentOf($id));

    foreach (['azonos' => 'R1', 'eltérő' => 'R2'] as $label => $location) {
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

    $suite->integration('AC-73 Átvétel és befejezés egyszerre, az átvétel az első: a befejezés a friss mennyiséggel értékel', static function (World $w) use ($package, $receive, $finish, $noDeadlock): void {
        $id = $package($w);
        $outcomes = $w->race($receive($w, $id, 100), $finish($w, $id));
        array_walk($outcomes, static fn ($outcome) => $outcome->assertSuccess());
        Assert::same('CLOSED', $w->noticeStatus($w->noticeOf($id)));
        $noDeadlock($outcomes);
    });

    $suite->integration('AC-73 Átvétel és befejezés egyszerre, a befejezés az első: az átvétel könyvelés nélkül elutasítva', static function (World $w) use ($package, $receive, $finish, $noDeadlock): void {
        $id = $package($w);
        [$first, $second] = $outcomes = $w->race($finish($w, $id), $receive($w, $id, 100));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::NoticeStatusNotAllowed);
        Assert::contains('már befejeződött', $second->error['message']);
        Assert::same([0, [0]], [$w->count('stock_movements'), $w->received($id)]);
        $noDeadlock($outcomes);
    });

    $suite->integration('Két befejezés egyszerre: az első nyer, egyetlen visszajelzés készül', static function (World $w) use ($package, $receive, $finish): void {
        $id = $package($w);
        $w->run($receive($w, $id, 100));
        [$first, $second] = $w->race($finish($w, $id), $finish($w, $id));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::NoticeStatusNotAllowed);
        Assert::same(1, $w->count('outbox_messages'));
    });

    $suite->integration('Két eltéréslezárás egyszerre: az első nyer, egyetlen visszajelzés készül', static function (World $w) use ($package, $finish): void {
        $id = $package($w);
        $w->run($finish($w, $id));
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
                $w->call('warehouse_worker', 'arrivePackage', $w->shipmentOf($id), 'K-1'),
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
        $arrive = static fn (): Call => $w->call('warehouse_worker', 'arrivePackage', $w->shipmentOf($id), 'K-1');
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
        $w->do('warehouse_worker', 'arrivePackage', $w->shipmentOf($id), 'K-1');
        [$first, $second] = $w->race($receive($w, $id, 5), $undo());
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::PackageHasReceipts);
    });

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

    $suite->integration('Javítás és betárolás egyszerre: a javítás a friss készletet látja, és leltárkérés készül', static function (World $w) use ($package, $receive, $noDeadlock): void {
        $id = $package($w);
        $w->location('N', 'NEW_PART');
        $receipt = $w->run($receive($w, $id, 100))->receiptId;
        [$first, $second] = $outcomes = $w->race(
            $w->call('warehouse_worker', 'putAway', 'R1', 'P-1', 100, 'N'),
            $w->call('trouble_shooter', 'correctReceipt', $receipt, 90, 'Elszámolás', 'N'),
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
