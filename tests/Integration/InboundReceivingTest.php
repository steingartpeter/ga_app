<?php

declare(strict_types=1);

use App\Domain\Inbound\ManualPackage;
use App\Domain\Inbound\NoticeStatus;
use App\Domain\Item\ItemStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ForbiddenException;
use App\Domain\Stock\StockMovementService;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Call;
use Tests\Support\Inbox;
use Tests\Support\InjectedFault;
use Tests\Support\Suite;
use Tests\Support\World;

/* Kolli átvétele, készletre vétel, javítás és lezárás (spec-02, 3.3–3.7). Minden adat kitalált. */
return static function (Suite $suite): void {
    /** T1 egy átvett kollija a megadott várt mennyiségekkel (P-1, P-2, …), N1 és N2 új cikk hely. @return array{int, int} tulajdonos, kolli */
    $package = static function (World $w, array $quantities = [100], bool $arrived = true): array {
        $owner = $w->owner('T1');
        $w->location('N1', 'NEW_PART');
        $w->location('N2', 'NEW_PART');
        $lines = [];
        foreach ($quantities as $index => $quantity) {
            $lines[] = [$w->item($owner, 'P-' . ($index + 1)), $quantity];
        }

        return [$owner, $w->package($owner, $lines, $arrived)];
    };
    $item = static fn (World $w, string $number): int => $w->column('SELECT id FROM items WHERE item_number = ?', [$number])[0];
    $receive = static fn (World $w, int $packageId, int $quantity, string $location = 'N1', string $code = 'P-1', StockStatus $status = StockStatus::Available, bool $confirmed = false): Call
        => $w->call('warehouse_worker', 'receive', $packageId, $code, $location, $quantity, $status, $confirmed);
    /** Két tulajdonos közös kamionja fájlból: T1 70001, T2 70002; és T1 külön szállítmánya. @return array{int, int, int} T1, T2, a közös szállítmány */
    $shared = static function (World $w): array {
        [$t1, $t2] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments'));
        Assert::same(1, $w->inbox()->run()->processed);
        $w->location('N1', 'NEW_PART');
        $w->location('N2', 'NEW_PART');

        return [$t1, $t2, $w->column("SELECT id FROM inbound_shipments WHERE shipment_number = '500001'")[0]];
    };
    $statuses = static fn (World $w): array => $w->column('SELECT status FROM inbound_notices ORDER BY id');
    $finish = static fn (World $w, int $packageId): string
        => array_values($w->finishShipment($w->shipmentOf($packageId))->notices)[0]->value;

    // ---------------------------------------------------------------- Kolli

    $suite->integration('AC-82 Az első kolli a szállítmány minden avizóját megnyitja, készlet nélkül', static function (World $w) use ($shared, $statuses): void {
        [, , $shipment] = $shared($w);
        $arrive = static fn (string $number): Call => $w->arriveCall($shipment, $number);
        $w->run($arrive('70001'));
        Assert::same(['RECEIVING', 'RECEIVING', 'ANNOUNCED'], $statuses($w));
        Assert::same(['ARRIVED', 'EXPECTED', 'EXPECTED'], $w->column('SELECT status FROM inbound_packages ORDER BY id'));
        Assert::same([0, 0], [$w->count('stock'), $w->count('stock_movements')]);
        $w->refused(ErrorCode::PackageAlreadyArrived, $arrive('70001'));
        $w->refused(ErrorCode::PackageNotFound, $arrive('70003'));
        $w->refused(ErrorCode::PackageNotFound, $arrive('99999'));
    });

    $suite->integration('Téves beolvasás visszavonható, amíg nincs készletre vett tétel', static function (World $w) use ($package, $receive): void {
        [, $id] = $package($w);
        $undo = static fn (): Call => $w->call('warehouse_worker', 'undoArrival', $id);
        [$arrival] = $w->rows('SELECT status, arrived_by, arrived_at, zone_location_id FROM inbound_packages WHERE id = ?', [$id]);
        $w->run($undo());
        $logged = json_decode($w->column("SELECT old_values FROM audit_log WHERE action = 'inbound_package.undo_arrival'")[0], true);
        ksort($arrival);
        ksort($logged);
        Assert::same($arrival, $logged, 'Az átvevő és az időpont a naplóban marad');
        $w->refused(ErrorCode::NoticeStatusNotAllowed, $undo());
        $w->arrive($w->shipmentOf($id), 'K-1');
        $receipt = $w->run($receive($w, $id, 5))->receiptId;
        $w->refused(ErrorCode::PackageHasReceipts, $undo());
        $w->do('trouble_shooter', 'correctReceipt', $receipt, 0, 'Rossz kolli');
        $w->run($undo());
        Assert::same('ANNOUNCED', $w->noticeStatus($w->noticeOf($id)), 'A nullára javított átvétel nem akadály');
        $w->do('warehouse_manager', 'closeNotArrived', $w->shipmentOf($id), 'Nem érkezett meg');
        Assert::same('CLOSED', $w->noticeStatus($w->noticeOf($id)));
    });

    $suite->integration('AC-89 Az utolsó átvett kolli visszavonása a szállítmány minden avizóját visszaállítja, a szállítmány visszavonható', static function (World $w) use ($shared, $statuses): void {
        [, , $shipment] = $shared($w);
        [$first, $second] = $w->column('SELECT id FROM inbound_packages ORDER BY id');
        $w->arrive($shipment, '70001');
        $w->arrive($shipment, '70002');
        $result = $w->do('warehouse_worker', 'undoArrival', $first);
        Assert::same([$w->noticeOf($first) => NoticeStatus::Receiving], $result->notices, 'A másik tulajdonos kollija még átvett');
        Assert::same(['RECEIVING', 'RECEIVING', 'ANNOUNCED'], $statuses($w));
        $w->refused(ErrorCode::PackageNotArrived, $w->call('warehouse_worker', 'undoArrival', $first));
        $result = $w->do('warehouse_worker', 'undoArrival', $second);
        Assert::same([$w->noticeOf($second) => NoticeStatus::Announced], $result->notices, 'Csak a kolli avizója látszik');
        Assert::same(['ANNOUNCED', 'ANNOUNCED', 'ANNOUNCED'], $statuses($w));
        Assert::same(2, $w->count('audit_log', "action = 'inbound_notice.change_status' AND JSON_UNQUOTE(new_values->'$.status') = 'ANNOUNCED'"));
        $w->do('warehouse_manager', 'cancelShipment', $shipment, 'Tévesen küldött');
        Assert::same(['CANCELLED', 'CANCELLED', 'ANNOUNCED'], $statuses($w));
    });

    $suite->integration('AC-89 Befejezett társavizó vagy nyitott ismeretlenáru-jelzés mellett az avizó RECEIVING marad', static function (World $w) use ($shared, $statuses): void {
        [, , $shipment] = $shared($w);
        [$first] = $w->column('SELECT id FROM inbound_packages ORDER BY id');
        $notice = $w->noticeOf($first);
        $arrive = static fn (): mixed => $w->arrive($shipment, '70001');
        $arrive();
        $goods = $w->do('warehouse_worker', 'reportUnknownGoods', $notice, 'Doboz', 1)->unknownGoodsId;
        $w->do('warehouse_worker', 'undoArrival', $first);
        Assert::same(['RECEIVING', 'RECEIVING', 'ANNOUNCED'], $statuses($w));
        $w->do('trouble_shooter', 'resolveUnknownGoods', $goods, 'Visszavitték');
        $arrive();
        $w->finishShipment($shipment);
        $w->do('warehouse_manager', 'reopen', $notice);
        $w->refused(ErrorCode::PackageDone, $w->call('warehouse_worker', 'undoArrival', $first));
        $w->do('warehouse_worker', 'reopenPackage', $first);
        $w->do('warehouse_worker', 'undoArrival', $first);
        Assert::same(['RECEIVING', 'DISCREPANCY', 'ANNOUNCED'], $statuses($w));
    });

    $suite->integration('AC-83 12 soros kolli: 8 betárolt sor, haladás 8/12, az áru azonnal használható, a többi később jön', static function (World $w) use ($package, $receive, $finish, $item): void {
        [, $id] = $package($w, array_fill(0, 12, 3));
        // Egy helyen egy cikk állhat, ezért minden tétel külön helyre kerül.
        for ($line = 1; $line <= 12; $line++) {
            $w->location("UJ-{$line}", 'NEW_PART');
        }
        for ($line = 1; $line <= 8; $line++) {
            $w->run($receive($w, $id, 3, "UJ-{$line}", "P-{$line}"));
        }
        $overview = $w->services->inbound->overview;
        $progress = static function () use ($w, $overview, $id): array {
            $row = $overview->package($w->actor('warehouse_worker'), $id);

            return [$row['received_line_count'], $row['line_count']];
        };
        Assert::same([8, 12], $progress());
        Assert::same(8, $w->count('stock_operations', "movement_type = 'RECEIPT'"));
        $w->location('A');
        $w->run($w->assignCall('UJ-1', 'P-1', 'A'));
        $w->run($w->reserveCall($w->ownerId('T1'), $item($w, 'P-1'), 3));
        Assert::same([3, 3], $w->stock($item($w, 'P-1'), 'A'));
        for ($line = 9; $line <= 12; $line++) {
            $w->run($receive($w, $id, 3, "UJ-{$line}", "P-{$line}"));
        }
        Assert::same([12, 12], $progress());
        Assert::same('CLOSED', $finish($w, $id));
    });

    $suite->integration('AC-84 Át nem vett kolliból nem vehető készletre tétel', static function (World $w) use ($shared, $receive): void {
        [, , $shipment] = $shared($w);
        [$first, $second] = $w->column('SELECT id FROM inbound_packages ORDER BY id');
        $w->refused(ErrorCode::PackageNotArrived, $receive($w, $first, 1, code: 'DEMO100'));
        $w->arrive($shipment, '70002');
        $w->refused(ErrorCode::PackageNotArrived, $receive($w, $first, 1, code: 'DEMO100'));
        $w->run($receive($w, $second, 1, code: 'DEMO100'));
    });

    $suite->integration('AC-16, AC-62, AC-85 A zónában két tulajdonos kollija állhat, egy új cikk helyen az árujuk nem', static function (World $w) use ($shared, $receive): void {
        [$t1, $t2, $shipment] = $shared($w);
        [$first, $second] = $w->column('SELECT id FROM inbound_packages ORDER BY id');
        foreach (['70001', '70002'] as $number) {
            $w->arrive($shipment, $number);
        }
        Assert::same(['ARRIVED', 'ARRIVED', null], [
            ...$w->column('SELECT status FROM inbound_packages WHERE zone_location_id = ?', [$w->locations['ZONA']]), $w->ownerOf('ZONA'),
        ]);
        $w->run($receive($w, $first, 4, code: 'DEMO100'));
        $e = $w->refused(ErrorCode::LocationNotUsable, $receive($w, $second, 10, code: 'DEMO100'));
        Assert::notContains('T1', $e->getMessage() . json_encode($e->details));
        $w->run($receive($w, $second, 10, 'N2', 'DEMO100'));
        Assert::same([$t1, $t2], [$w->ownerOf('N1'), $w->ownerOf('N2')]);
    });

    // ---------------------------------------------------------------- Készletre vétel

    $suite->integration('AC-52 Több beszerzési tétel: egy RECEIPT, elosztás a fájl sorrendjében', static function (World $w) use ($receive): void {
        [, , $item] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture());
        $w->inbox()->run();
        $w->location('N1', 'NEW_PART');
        [$id] = $w->column('SELECT id FROM inbound_packages');
        $w->arrive($w->shipmentOf($id), '70001');
        $operation = $w->run($receive($w, $id, 6, code: 'DEMO100'))->operationId;
        Assert::same([4, 2], $w->received($id));
        Assert::same([1, 1], [$w->count('stock_operations'), $w->count('stock_movements')]);
        Assert::same(
            [['reference_type' => 'INBOUND_PACKAGE', 'reference_id' => $id]],
            $w->rows('SELECT reference_type, reference_id FROM stock_operations WHERE id = ?', [$operation]),
        );
        Assert::same([6, 0], $w->stock($item, 'N1'));
    });

    $suite->integration('Hat beszerzési tétel: a hiány az utolsón, a többlet a legutolsón jelenik meg (3.4)', static function (World $w) use ($receive): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('N1', 'NEW_PART');
        $id = $w->package($owner, array_map(static fn (int $n): array => [$item, $n], [4, 3, 4, 4, 3, 4]));
        $w->run($receive($w, $id, 9));
        $w->location('Z', 'BLOCKED');
        Assert::same([4, 3, 2, 0, 0, 0], $w->received($id));
        $w->run($receive($w, $id, 11, 'Z', status: StockStatus::Damaged));
        Assert::same([4, 3, 4, 4, 3, 2], $w->received($id));
        Assert::same([0, 0, 2, 4, 3, 2], $w->column('SELECT damaged_quantity FROM inbound_lines ORDER BY id'));
        $w->run($receive($w, $id, 7, confirmed: true));
        Assert::same([4, 3, 4, 4, 3, 9], $w->received($id));
    });

    $suite->integration('AC-55 Két részlet a standard helyre: két RECEIPT, az avizó RECEIVING marad', static function (World $w) use ($receive): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'L', 1);
        $id = $w->package($owner, [[$item, 100]]);
        $w->run($receive($w, $id, 60, 'L'));
        $w->run($receive($w, $id, 40, 'L'));
        Assert::same([[100], 2, 'RECEIVING', [101, 0]], [
            $w->received($id),
            $w->count('stock_operations', "movement_type = 'RECEIPT' AND reference_id = {$id}"),
            $w->noticeStatus($w->noticeOf($id)),
            $w->stock($item, 'L'),
        ]);
    });

    $suite->integration('AC-56 Többlet megerősítés nélkül elutasítva, a várt és az új összes mennyiséggel', static function (World $w) use ($package, $receive): void {
        [, $id] = $package($w);
        $w->run($receive($w, $id, 90));
        $e = $w->refused(ErrorCode::SurplusNotConfirmed, $receive($w, $id, 15));
        Assert::same([100, 105], [$e->details['expected'], $e->details['total']]);
        $w->run($receive($w, $id, 15, confirmed: true));
        Assert::same([105], $w->received($id));
    });

    $suite->integration('AC-57 Sérült áru csak BLOCKED helyre, DAMAGED készletként, a tétel sérült mennyiségével; ON_HOLD nem kérhető', static function (World $w) use ($package, $receive, $item, $finish): void {
        [, $id] = $package($w, [3]);
        $w->location('Z', 'BLOCKED');
        $w->refused(ErrorCode::LocationWrongType, $receive($w, $id, 3, status: StockStatus::Damaged));
        $w->refused(ErrorCode::InvalidInput, $receive($w, $id, 3, status: StockStatus::OnHold));
        $w->run($receive($w, $id, 3, 'Z', status: StockStatus::Damaged));
        Assert::same([3, 0], $w->stock($item($w, 'P-1'), 'Z', 'DAMAGED'));
        Assert::same([3], $w->column('SELECT damaged_quantity FROM inbound_lines'));
        Assert::same('DISCREPANCY', $finish($w, $id), 'A sérült áru eltérés');
    });

    $suite->integration('AC-58 A tulajdonost és az avizált jelleget a szerver adja, a kérésben nincs rá mező', static function (World $w) use ($package, $receive, $item): void {
        $names = array_map(
            static fn (ReflectionParameter $p): string => $p->getName(),
            (new ReflectionMethod(StockMovementService::class, 'receive'))->getParameters(),
        );
        Assert::same([], array_intersect($names, ['ownerId', 'itemId', 'advised']));
        [, $id] = $package($w);
        $foreign = $w->item($w->owner('T2'), 'P-1');
        $w->run($receive($w, $id, 1));
        Assert::same([[1, 0], null], [$w->stock($item($w, 'P-1'), 'N1'), $w->stock($foreign, 'N1')]);
    });

    $suite->integration('AC-59 Kifutó cikk avizált tételként AVAILABLE, nem avizáltként csak BLOCKED helyre, ON_HOLD', static function (World $w) use ($package, $receive, $item, $finish): void {
        [, $id] = $package($w, [5]);
        $w->do('admin', 'changeStatus', $item($w, 'P-1'), ItemStatus::PhasingOut);
        Assert::same(StockStatus::Available, $w->run($receive($w, $id, 7, confirmed: true))->stockStatus, 'A többlet is avizált');
        $other = $w->package($w->ownerId('T1'), []);
        $w->do('trouble_shooter', 'addLine', $other, 'P-1');
        $w->location('Z', 'BLOCKED');
        $w->refused(ErrorCode::LocationWrongType, $receive($w, $other, 2));
        Assert::same(StockStatus::OnHold, $w->run($receive($w, $other, 2, 'Z'))->stockStatus);
        Assert::same([2], $w->column('SELECT on_hold_quantity FROM inbound_lines WHERE package_id = ?', [$other]));
        Assert::same('DISCREPANCY', $finish($w, $other));
    });

    $suite->integration('AC-60 Nem avizált cikk: a dolgozónak elutasítva, a jogosult felvétele után átvehető', static function (World $w) use ($package, $receive): void {
        [$owner, $id] = $package($w);
        $w->item($owner, 'P-9');
        $e = $w->refused(ErrorCode::ItemNotOnNotice, $receive($w, $id, 2, code: 'P-9'));
        $unknown = $w->refused(ErrorCode::ItemNotOnNotice, $receive($w, $id, 2, code: 'NINCS'));
        Assert::same([true, false], [$e->details['known_item'], $unknown->details['known_item']]);
        Assert::throws(ForbiddenException::class, static fn (): mixed => $w->do('warehouse_worker', 'addLine', $id, 'P-9'));
        $w->do('trouble_shooter', 'addLine', $id, 'P-9');
        $w->refused(ErrorCode::ItemOnPackage, $w->call('trouble_shooter', 'addLine', $id, 'P-9'));
        $w->refused(ErrorCode::ItemOnPackage, $w->call('trouble_shooter', 'addLine', $id, 'P-1'));
        $w->run($receive($w, $id, 2, 'N2', 'P-9'));
        Assert::same([0, 2], $w->received($id));
    });

    $suite->integration('A kód a kolli cikkei között oldódik fel: a törzs másik cikkének azonos kódja nem számít (3.6)', static function (World $w) use ($package, $receive, $item): void {
        [$owner, $id] = $package($w);
        $w->item($owner, 'P-5', 'P-1');
        $w->run($receive($w, $id, 1));
        Assert::same([1, 0], $w->stock($item($w, 'P-1'), 'N1'));

        // Vonalkóddal avizált cikk, amelynek kódja egy kollin kívüli cikk cikkszáma.
        $barcoded = $w->package($owner, [[$item($w, 'P-5'), 2]]);
        $w->run($receive($w, $barcoded, 2, 'N2'));
        Assert::same([2, 0], $w->stock($item($w, 'P-5'), 'N2'));

        $both = $w->package($owner, [[$item($w, 'P-1'), 2], [$item($w, 'P-5'), 2]]);
        $w->refused(ErrorCode::ItemAmbiguous, $receive($w, $both, 1));
        $w->run($receive($w, $both, 1, 'N2', 'P-5'));

        $w->item($owner, 'P-6');
        $neither = $w->package($owner, [[$item($w, 'P-6'), 2]]);
        $w->location('N3', 'NEW_PART');
        $e = $w->refused(ErrorCode::ItemNotOnNotice, $receive($w, $neither, 1, 'N3'));
        Assert::same(['known_item' => true], $e->details);
        $w->item($w->owner('T2'), 'IDEGEN');
        $e = $w->refused(ErrorCode::ItemNotOnNotice, $receive($w, $neither, 1, 'N3', 'IDEGEN'));
        Assert::same(['known_item' => false], $e->details);
    });

    $suite->integration('AC-61 Kézi avizót a dolgozó és az admin nem hozhat létre', static function (World $w) use ($package): void {
        [$owner] = $package($w);
        foreach (['warehouse_worker', 'admin'] as $role) {
            Assert::throws(ForbiddenException::class, static fn (): mixed => $w->do(
                $role, 'createManualShipment', $owner, 'KEZI', [new ManualPackage('K', [], 'SZ')],
            ));
        }
    });

    $suite->integration('AC-64 Ismételt request_id az eredeti választ adja; eltérő tartalommal elutasítva', static function (World $w) use ($package, $receive): void {
        [, $id] = $package($w);
        $call = $receive($w, $id, 60);
        $first = $w->run($call);
        $before = $w->snapshot();
        Assert::same($first->toArray(), $w->run($call)->toArray());
        $w->assertUnchanged($before, 'Az ismétlés könyvelt');
        $w->refused(ErrorCode::RequestIdReused, new Call(
            $call->actor, 'receive', [$id, 'P-1', 'N1', 60, StockStatus::Available, true], $call->requestId,
        ));
    });

    $suite->integration('AC-65 Az avizó léptetésének hibája a készletet, a naplót, az átvételt és a tételt is visszagörgeti', static function (World $w) use ($package, $receive): void {
        [, $id] = $package($w);
        $w->location('A');
        $receipt = $w->run($receive($w, $id, 60))->receiptId;
        $calls = [
            $receive($w, $id, 40),
            $w->call('trouble_shooter', 'correctReceipt', $receipt, 50, 'Elszámolás'),
        ];
        $w->modules->failing = true;
        foreach ($calls as $call) {
            $before = $w->snapshot();
            Assert::throws(InjectedFault::class, static fn (): mixed => $w->run($call));
            $w->assertUnchanged($before, 'Részleges könyvelés');
        }
        $w->modules->failing = false;
        $w->run($w->assignCall('N1', 'P-1', 'A'));
        $w->modules->failing = true;
        $call = $w->call('trouble_shooter', 'correctReceipt', $receipt, 50, 'Elszámolás');
        $before = $w->snapshot();
        Assert::throws(InjectedFault::class, static fn (): mixed => $w->run($call));
        $w->assertUnchanged($before, 'Részleges leltárkérés');
        $w->modules->failing = false;
        $w->run($call);
        $w->run($receive($w, $id, 40, 'A'));
    });

    // ---------------------------------------------------------------- Javítás

    /** 100 darab betárolva az egyébként üres A standard helyre. @return array{int, int, int} cikk, kolli, átvétel */
    $received100 = static function (World $w, int $reserved = 0) use ($receive): array {
        $owner = $w->owner('T1');
        $w->location('N1', 'NEW_PART');
        $item = $w->stocked($owner, 'P-1', 'A', 1);
        $w->location('Z', 'BLOCKED');
        $block = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 1, 'Z', StockStatus::Damaged)->taskId;
        $w->do('warehouse_worker', 'confirmBlock', $block, 'Z');
        $id = $w->package($owner, [[$item, 100]]);
        $receipt = $w->run($receive($w, $id, 100, 'A'))->receiptId;
        if ($reserved > 0) {
            $w->run($w->reserveCall($owner, $item, $reserved));
        }

        return [$item, $id, $receipt];
    };
    $correct = static fn (World $w, int $receipt, int $quantity, ?string $count = null): Call
        => $w->call('trouble_shooter', 'correctReceipt', $receipt, $quantity, 'Elszámolás', $count);

    $suite->integration('AC-66 100 helyett 90: +90 RECEIPT és −100 REVERSAL, az eredeti sor változatlan', static function (World $w) use ($received100, $correct): void {
        [$item, $id, $receipt] = $received100($w);
        $before = $w->rows('SELECT * FROM stock_movements ORDER BY id');
        $result = $w->run($correct($w, $receipt, 90));
        Assert::same([[90, 0], [90]], [$w->stock($item, 'A'), $w->received($id)]);
        $after = $w->rows('SELECT * FROM stock_movements ORDER BY id');
        Assert::same($before, array_slice($after, 0, count($before)));
        Assert::same([90, -100], array_column(array_slice($after, count($before)), 'quantity'));
        Assert::same([['A', 'AVAILABLE', 90]], $w->movements($result->operationId));
        Assert::same([['A', 'AVAILABLE', -100]], $w->movements($result->reversalOperationId));
        Assert::same(
            [['REVERSED', $result->receiptId], ['VALID', null]],
            array_map(array_values(...), $w->rows(
                'SELECT status, replacement_receipt_id FROM inbound_receipts WHERE package_id = ? ORDER BY id', [$id],
            )),
        );
    });

    $suite->integration('AC-67 85 foglalt darab mellett a különbség szabad: a javítás könyvelhető, a foglalás marad', static function (World $w) use ($received100, $correct): void {
        [$item, $id, $receipt] = $received100($w, 85);
        $w->run($correct($w, $receipt, 90));
        Assert::same([[90, 85], [90]], [$w->stock($item, 'A'), $w->received($id)]);
    });

    $suite->integration('AC-66 Új cikk nullára javított könyvelése felszabadítja a NEW_PART helyet', static function (World $w) use ($package, $receive, $correct, $item): void {
        [$owner, $id] = $package($w);
        $receipt = $w->run($receive($w, $id, 100))->receiptId;
        Assert::same($owner, $w->ownerOf('N1'));
        $w->run($correct($w, $receipt, 0));
        Assert::same([null, null, [0]], [$w->stock($item($w, 'P-1'), 'N1'), $w->ownerOf('N1'), $w->received($id)]);
    });

    $suite->integration('AC-68, AC-149 95 foglalt darab mellett: nincs mozgás, leltárkérés a standard helyre, a visszajelzésben 90', static function (World $w) use ($received100, $correct, $finish): void {
        [$item, $id, $receipt] = $received100($w, 95);
        $operations = $w->count('stock_operations');
        $result = $w->run($correct($w, $receipt, 90));
        Assert::same([$operations, [100, 95]], [$w->count('stock_operations'), $w->stock($item, 'A')]);
        Assert::same(null, $result->operationId);
        Assert::same(
            [[$w->locations['A'], 'RECEIPT_ERROR', $receipt]],
            array_map(array_values(...), $w->rows('SELECT location_id, reason_code, inbound_receipt_id FROM count_requests')),
        );
        Assert::same([[100, 10]], array_map(array_values(...), $w->rows(
            'SELECT received_quantity, count_pending_quantity FROM inbound_lines WHERE package_id = ?', [$id],
        )));
        $w->refused(ErrorCode::ReceiptNotValid, $correct($w, $receipt, 80));
        Assert::same('DISCREPANCY', $finish($w, $id));
        $w->do('warehouse_manager', 'closeDiscrepancy', $w->noticeOf($id), 'Elszámolás');
        $content = $w->column('SELECT content FROM outbox_messages WHERE reference_id = ?', [$w->noticeOf($id)])[0];
        Assert::contains('SZLA-2;K-2;P-1;100;90;0;0;', $content);
    });

    $suite->integration('AC-69 Javított átvétel nem javítható újra, a helyébe lépő igen; nagyobb mennyiségre nem', static function (World $w) use ($received100, $correct): void {
        [$item, $id, $receipt] = $received100($w);
        $w->refused(ErrorCode::InvalidInput, $correct($w, $receipt, 100));
        $second = $w->run($correct($w, $receipt, 90))->receiptId;
        $w->refused(ErrorCode::ReceiptNotValid, $correct($w, $receipt, 80));
        $w->run($correct($w, $second, 0));
        Assert::same([[0, 0], [0]], [$w->stock($item, 'A'), $w->received($id)]);
        $w->refused(ErrorCode::ReceiptNotValid, $correct($w, $second, 0));
    });

    $suite->integration('AC-70 Nyitott „nem fér el” jelzés alatt a javítás elutasítva, a visszavonása után könyvelhető', static function (World $w) use ($received100, $correct): void {
        [$item, $id, $receipt] = $received100($w);
        $more = $w->package($w->ownerId('T1'), [[$item, 10]]);
        $report = $w->do('warehouse_worker', 'reportNoFit', $more, 'P-1', 10)->reportId;
        $w->refused(ErrorCode::ItemHasNoFitReport, $correct($w, $receipt, 90));
        $w->do('warehouse_worker', 'cancelNoFitReport', $report);
        $w->run($correct($w, $receipt, 90));
        Assert::same([90], $w->received($id));
    });

    $suite->integration('Feloldásra lefoglalt áru nem könyvelhető vissza; sérült árunál a leltározandó hely kötelező', static function (World $w) use ($package, $receive, $correct): void {
        [, $id] = $package($w, [10]);
        $w->location('Z', 'BLOCKED');
        $receipt = $w->run($receive($w, $id, 10, 'Z', status: StockStatus::Damaged))->receiptId;
        $w->do('trouble_shooter', 'startUnblock', 'Z', 'P-1', StockStatus::Damaged, 10, 'N1');
        $w->refused(ErrorCode::CountLocationRequired, $correct($w, $receipt, 8));
        $w->run($correct($w, $receipt, 8, 'Z'));
        Assert::same([$w->locations['Z']], $w->column('SELECT location_id FROM count_requests'));
    });

    // ---------------------------------------------------------------- Lezárás

    $suite->integration('AC-71 Egyező avizó befejezéskor CLOSED, egyetlen outbox sorral', static function (World $w) use ($package, $receive, $finish): void {
        [$owner, $id] = $package($w);
        $w->run($receive($w, $id, 100));
        Assert::same('CLOSED', $finish($w, $id));
        Assert::same(
            [[$owner, 'RECEIPT_FEEDBACK', $w->noticeOf($id), 'PENDING', null]],
            array_map(array_values(...), $w->rows('SELECT owner_id, message_type, reference_id, status, channel_id FROM outbox_messages')),
        );
        $w->refused(ErrorCode::NoticeStatusNotAllowed, $w->call('warehouse_worker', 'finishReceiving', $w->shipmentOf($id)));
    });

    /** Könyvelés nélkül maradt áru: név → [előkészítés, amely az átvett kollit adja, tétel a listában, üres kolli a listában]. */
    $unbooked = [
        'kézi avizó könyvelés nélkül' => [static function (World $w) use ($package): int {
            [$owner] = $package($w);
            $created = $w->do('warehouse_manager', 'createManualShipment', $owner, 'KEZI', [new ManualPackage('K', ['P-1'], 'KSZ')]);
            $w->arrive($created->shipmentId, 'K');

            return $created->packageIds[0];
        }, 1, 1],
        'átvett kolli tétel nélkül' => [static function (World $w) use ($package): int {
            [$owner] = $package($w);

            return $w->package($owner, []);
        }, 0, 1],
        'egyező kamion és nem könyvelt nem avizált tétel' => [static function (World $w) use ($package, $receive): int {
            [$owner, $id] = $package($w);
            $w->run($receive($w, $id, 100));
            $w->item($owner, 'P-9');
            $w->do('trouble_shooter', 'addLine', $id, 'P-9');

            return $id;
        }, 1, 0],
        'egyező kolli mellett átvett, üres kolli' => [static function (World $w) use ($package, $receive): int {
            [, $id] = $package($w);
            $w->run($receive($w, $id, 100));
            $w->do('trouble_shooter', 'addPackage', $w->noticeOf($id), new ManualPackage('K-9'));
            $w->arrive($w->shipmentOf($id), 'K-9');

            return $id;
        }, 0, 1],
        'nem avizált tétel nullára javított átvétele' => [static function (World $w) use ($package, $receive, $correct): int {
            [$owner, $id] = $package($w);
            $w->run($receive($w, $id, 100));
            $w->item($owner, 'P-9');
            $w->do('trouble_shooter', 'addLine', $id, 'P-9');
            $w->run($correct($w, $w->run($receive($w, $id, 3, 'N2', 'P-9'))->receiptId, 0));

            return $id;
        }, 1, 0],
        'egyedül a kolliban nullára javított átvétel' => [static function (World $w) use ($package, $receive, $correct): int {
            [, $id] = $package($w);
            $w->run($correct($w, $w->run($receive($w, $id, 100))->receiptId, 0));

            return $id;
        }, 1, 1],
    ];
    foreach ($unbooked as $name => [$prepare, $lines, $packages]) {
        $suite->integration("Könyvelés nélküli áru nem egyezés, a listában látszik, lezárható és átvehető (3.5): {$name}", static function (World $w) use ($prepare, $lines, $packages, $receive, $finish): void {
            $id = $prepare($w);
            [$notice, $shipment] = [$w->noticeOf($id), $w->shipmentOf($id)];
            $differences = static fn (): array => $w->services->inbound->overview->differences($w->actor('warehouse_worker'), $shipment);
            // Amíg a kolli kipakolásra vár, külön listában áll.
            $open = $differences();
            Assert::same([$lines, 0], [count($open['lines']), count($open['packages_without_stock'])]);
            Assert::true(in_array($id, array_column($open['packages_not_done'], 'id'), true), 'A nyitott kolli nem látszik.');
            Assert::same('DISCREPANCY', $finish($w, $id));
            Assert::same([], $differences()['packages_not_done']);
            Assert::same(0, $w->count('outbox_messages', "reference_id = {$notice}"));
            Assert::same([$lines, $packages], [count($differences()['lines']), count($differences()['packages_without_stock'])]);

            $w->do('warehouse_manager', 'reopen', $notice);
            $w->do('warehouse_worker', 'reopenPackage', $id);
            $w->item($w->ownerId('T1'), 'P-10');
            $w->do('trouble_shooter', 'addLine', $id, 'P-10');
            $w->run($receive($w, $id, 2, 'N2', 'P-10'));
            Assert::same('DISCREPANCY', $finish($w, $id));
            $w->do('warehouse_manager', 'closeDiscrepancy', $notice, 'Tisztázva');
            Assert::same(['CLOSED', 1], [$w->noticeStatus($notice), $w->count('outbox_messages', "reference_id = {$notice}")]);
        });
    }

    $suite->integration('Könyvelés nélküli nem avizált áru átvétel nélkül is lezárható megjegyzéssel', static function (World $w) use ($unbooked, $finish): void {
        $id = $unbooked['kézi avizó könyvelés nélkül'][0]($w);
        $finish($w, $id);
        $w->do('trouble_shooter', 'closeDiscrepancy', $w->noticeOf($id), 'A fuvarozó visszavitte');
        Assert::same('CLOSED', $w->noticeStatus($w->noticeOf($id)));
    });

    $suite->integration('Nullára jelentett, leltárra váró átvétel is eltérés, és a visszajelzésben 0 darab', static function (World $w) use ($received100, $correct, $finish): void {
        [, $id, $receipt] = $received100($w, 1);
        $w->run($correct($w, $receipt, 0));
        Assert::same('DISCREPANCY', $finish($w, $id));
        $w->do('warehouse_manager', 'closeDiscrepancy', $w->noticeOf($id), 'Leltár javítja');
        Assert::contains(';P-1;100;0;0;0;', $w->column('SELECT content FROM outbox_messages WHERE reference_id = ?', [$w->noticeOf($id)])[0]);
    });

    $suite->integration('AC-72 Hiányos avizó: DISCREPANCY, átvétel elutasítva; a vezető lezárja, a dolgozó nem; visszaadható', static function (World $w) use ($package, $receive, $finish): void {
        [, $id] = $package($w);
        $notice = $w->noticeOf($id);
        $w->run($receive($w, $id, 90));
        Assert::same('DISCREPANCY', $finish($w, $id));
        Assert::same(0, $w->count('outbox_messages'));
        $w->refused(ErrorCode::NoticeStatusNotAllowed, $receive($w, $id, 10));
        Assert::throws(ForbiddenException::class, static fn (): mixed => $w->do('warehouse_worker', 'closeDiscrepancy', $notice, 'X'));
        $w->refused(ErrorCode::InvalidInput, $w->call('warehouse_manager', 'closeDiscrepancy', $notice, ' '));
        $w->do('warehouse_manager', 'reopen', $notice);
        $w->refused(ErrorCode::PackageDone, $receive($w, $id, 4));
        $w->do('warehouse_worker', 'reopenPackage', $id);
        $w->run($receive($w, $id, 4));
        Assert::same('DISCREPANCY', $finish($w, $id));
        $w->do('warehouse_manager', 'closeDiscrepancy', $notice, 'A többi elveszett');
        Assert::same(['CLOSED', 1], [$w->noticeStatus($notice), $w->count('outbox_messages')]);
    });

    $suite->integration('AC-74 Lezárt avizóra átvétel, javítás, visszavonás és minden más módosítás elutasítva', static function (World $w) use ($package, $receive, $correct, $finish): void {
        [, $id] = $package($w);
        $receipt = $w->run($receive($w, $id, 100))->receiptId;
        $finish($w, $id);
        [$notice, $shipment] = [$w->noticeOf($id), $w->shipmentOf($id)];
        foreach ([
            $receive($w, $id, 1, confirmed: true),
            $correct($w, $receipt, 90),
            $w->call('warehouse_worker', 'undoArrival', $id),
            $w->call('warehouse_worker', 'finishPackage', $id),
            $w->call('warehouse_worker', 'reopenPackage', $id),
            $w->call('warehouse_worker', 'reportUnknownGoods', $notice, 'Doboz', 1),
            $w->call('warehouse_manager', 'cancelShipment', $shipment, 'X'),
            $w->call('warehouse_manager', 'closeNotArrived', $shipment, 'X'),
            $w->call('warehouse_manager', 'reopen', $notice),
            $w->call('warehouse_manager', 'closeDiscrepancy', $notice, 'X'),
            $w->call('warehouse_manager', 'cancelManualNotice', $notice, 'X'),
            $w->call('warehouse_manager', 'addPackage', $notice, new ManualPackage('K-9')),
            $w->call('warehouse_manager', 'addLine', $id, 'P-1'),
        ] as $call) {
            $w->refused(ErrorCode::NoticeStatusNotAllowed, $call);
        }
    });

    $suite->integration('AC-86 Közös szállítmány: az egyező avizó lezárul visszajelzéssel, a hiányos eltérésre vár', static function (World $w) use ($shared, $receive, $statuses): void {
        [$t1, , $shipment] = $shared($w);
        [$first] = $w->column('SELECT id FROM inbound_packages ORDER BY id');
        $w->arrive($shipment, '70001');
        $w->run($receive($w, $first, 4, code: 'DEMO100'));
        $w->finishShipment($shipment);
        Assert::same(['CLOSED', 'DISCREPANCY', 'ANNOUNCED'], $statuses($w));
        Assert::same([$t1], $w->column('SELECT owner_id FROM outbox_messages'));
    });

    $suite->integration('AC-49 Meg nem kezdett szállítmány visszavonása: minden avizó CANCELLED, átvétel nem könyvelhető', static function (World $w) use ($shared, $statuses): void {
        [, , $shipment] = $shared($w);
        $w->do('warehouse_manager', 'cancelShipment', $shipment, 'Tévesen küldött');
        Assert::same(['CANCELLED', 'CANCELLED', 'ANNOUNCED'], $statuses($w));
        Assert::same(0, $w->count('outbox_messages'));
        $w->refused(ErrorCode::NoticeStatusNotAllowed, $w->arriveCall($shipment, '70001'));

        $other = $w->column("SELECT id FROM inbound_shipments WHERE shipment_number = '500002'")[0];
        $w->arrive($other, '70003');
        $w->refused(ErrorCode::NoticeStatusNotAllowed, $w->call('warehouse_manager', 'cancelShipment', $other, 'Késő'));
        $w->refused(ErrorCode::NoticeStatusNotAllowed, $w->call('warehouse_manager', 'closeNotArrived', $other, 'Késő'));
    });

    $suite->integration('Meg nem érkezett szállítmány teljes hiánnyal zárul, visszajelzéssel', static function (World $w) use ($shared, $statuses): void {
        [, , $shipment] = $shared($w);
        $w->do('trouble_shooter', 'closeNotArrived', $shipment, 'Nem érkezett meg');
        Assert::same(['CLOSED', 'CLOSED', 'ANNOUNCED'], $statuses($w));
        Assert::contains(';70002;DEMO100;10;0;0;0;', $w->column('SELECT content FROM outbox_messages ORDER BY id')[1]);
    });

    // ---------------------------------------------------------------- Engedélyezés

    $suite->integration('Kézi szállítmány: foglalt szállítmány- és számlaszám, ismétlődő kolli és hiányzó számla elutasítva', static function (World $w) use ($shared): void {
        [$t1, $t2] = $shared($w);
        $create = static fn (int $owner, string $number, ManualPackage ...$packages): Call
            => $w->call('warehouse_manager', 'createManualShipment', $owner, $number, $packages);
        $w->refused(ErrorCode::ShipmentExists, $create($t1, '500001', new ManualPackage('K', [], 'UJ-1')));
        $w->refused(ErrorCode::InvoiceExists, $create($t1, 'KEZI', new ManualPackage('K', [], '9001')));
        $w->refused(ErrorCode::PackageExists, $create($t1, 'KEZI', new ManualPackage('K', [], 'UJ-1'), new ManualPackage('K', [], 'UJ-1')));
        $w->refused(ErrorCode::InvalidInput, $create($t1, 'KEZI', new ManualPackage('K')));
        $w->refused(ErrorCode::InvalidInput, $create($t1, 'KEZI'));
        $w->refused(ErrorCode::ItemNotFound, $create($t1, 'KEZI', new ManualPackage('K', ['NINCS'], 'UJ-1')));
        $w->refused(ErrorCode::ItemOnPackage, $create($t1, 'KEZI', new ManualPackage('K', ['DEMO100', 'demo100'], 'UJ-1')));
        $w->run($create($t2, '500002', new ManualPackage('K', [], '9001')));
    });

    $suite->integration('Visszavont szállítmány áruja az eredeti avizóra hivatkozó kézi avizóval vehető át (3.3)', static function (World $w) use ($shared, $receive, $finish): void {
        [$t1, $t2, $shipment] = $shared($w);
        [$original] = $w->column('SELECT id FROM inbound_notices ORDER BY id');
        $create = static fn (int $owner, int $notice): Call => $w->call(
            'warehouse_manager', 'createManualShipment', $owner, '500001-B', [new ManualPackage('70001', ['DEMO100'])], $notice,
        );
        $w->refused(ErrorCode::NoticeStatusNotAllowed, $create($t1, $original));
        $w->do('warehouse_manager', 'cancelShipment', $shipment, 'Tévesen küldött');
        $w->refused(ErrorCode::NoticeNotFound, $create($t2, $original));
        $created = $w->run($create($t1, $original));
        [$package] = $created->packageIds;
        $w->arrive($created->shipmentId, '70001');
        $w->run($receive($w, $package, 7, code: 'DEMO100'));
        Assert::same('DISCREPANCY', $finish($w, $package), 'A nem avizált áru mindig eltérés');
        $w->do('warehouse_manager', 'closeDiscrepancy', $w->noticeOf($package), 'Rendben');
        Assert::contains("\r\n9001;70001;DEMO100;0;7;0;0;", $w->column('SELECT content FROM outbox_messages')[0]);
    });

    $suite->integration('Kézi avizó csak átvett áru és nyitott jelzés nélkül szüntethető meg; fájlból érkezett soha', static function (World $w) use ($shared, $receive, $correct): void {
        [$t1, , $shipment] = $shared($w);
        $w->arrive($shipment, '70001');
        $cancel = static fn (int $notice): Call => $w->call('warehouse_manager', 'cancelManualNotice', $notice, 'Téves felvétel');
        $w->refused(ErrorCode::NoticeNotManual, $cancel($w->column('SELECT id FROM inbound_notices ORDER BY id')[0]));

        $created = $w->do('warehouse_manager', 'createManualShipment', $t1, 'KEZI', [new ManualPackage('K', ['DEMO100'], 'UJ-1')]);
        [$package] = $created->packageIds;
        $notice = $w->noticeOf($package);
        $w->refused(ErrorCode::NoticeStatusNotAllowed, $cancel($notice));
        $w->arrive($created->shipmentId, 'K');
        $receipt = $w->run($receive($w, $package, 3, code: 'DEMO100'))->receiptId;
        $w->refused(ErrorCode::NoticeHasReceipts, $cancel($notice));
        $w->run($correct($w, $receipt, 0));
        $goods = $w->do('warehouse_worker', 'reportUnknownGoods', $notice, 'Doboz', 1)->unknownGoodsId;
        $w->refused(ErrorCode::UnknownGoodsOpen, $cancel($notice));
        $w->do('warehouse_manager', 'resolveUnknownGoods', $goods, 'Visszavitték');
        $w->run($cancel($notice));
        Assert::same(['CANCELLED', 0], [$w->noticeStatus($notice), $w->count('outbox_messages')]);
    });

    $suite->integration('A listán nem szereplő kolli átvehető, az azonosítója az egész kamionon egyedi', static function (World $w) use ($shared, $receive): void {
        [, , $shipment] = $shared($w);
        [$first] = $w->column('SELECT id FROM inbound_notices ORDER BY id');
        $add = static fn (string $number): Call => $w->call('trouble_shooter', 'addPackage', $first, new ManualPackage($number, ['DEMO200']));
        $w->refused(ErrorCode::PackageExists, $add('70001'));
        $w->refused(ErrorCode::PackageExists, $add('70002'));
        [$package] = $w->run($add('79999'))->packageIds;
        Assert::same('ANNOUNCED', $w->noticeStatus($first));
        $w->arrive($shipment, '79999');
        $w->run($receive($w, $package, 4, code: 'DEMO200'));
        Assert::same([4], $w->received($package));
    });

    $suite->integration('Nyitott ismeretlenáru-jelzés mellett az egyező avizó is eltérés, és nem zárható le', static function (World $w) use ($package, $receive, $finish): void {
        [, $id] = $package($w);
        $notice = $w->noticeOf($id);
        $goods = $w->do('warehouse_worker', 'reportUnknownGoods', $notice, 'Címke nélküli doboz', 2, $id)->unknownGoodsId;
        $w->run($receive($w, $id, 100));
        Assert::same('DISCREPANCY', $finish($w, $id));
        $close = static fn (): Call => $w->call('trouble_shooter', 'closeDiscrepancy', $notice, 'Rendben');
        $w->refused(ErrorCode::UnknownGoodsOpen, $close());
        $resolve = static fn (): Call => $w->call('trouble_shooter', 'resolveUnknownGoods', $goods, 'A fuvarozó visszavitte');
        $w->run($resolve());
        $w->refused(ErrorCode::UnknownGoodsClosed, $resolve());
        $w->run($close());
    });
};
