<?php

declare(strict_types=1);

use App\Domain\Inbound\InboundFileStatus;
use App\Domain\Inbound\NoticeStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ForbiddenException;
use App\Domain\Shared\Page;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Inbox;
use Tests\Support\Suite;
use Tests\Support\World;

/* A beérkeztetés lekérdezései: tulajdonosi szűrés, tételérték, haladás, eltérések. Minden adat kitalált. */
return static function (Suite $suite): void {
    /** T1 és T2 közös kamionja (500001) és T1 külön kamionja (500002). @return array{int, int, int} T1, T2, a közös szállítmány */
    $shared = static function (World $w): array {
        [$t1, $t2] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments'));
        Assert::same(1, $w->inbox()->run()->processed);

        return [$t1, $t2, $w->column("SELECT id FROM inbound_shipments WHERE shipment_number = '500001'")[0]];
    };

    $suite->integration('AC-87 Közös szállítmányból a tulajdonos felhasználója csak a saját avizóját és tételeit látja', static function (World $w) use ($shared): void {
        [$t1, $t2, $shipment] = $shared($w);
        $overview = $w->services->inbound->overview;
        $user = $w->actorOf('owner_user', $t2);
        $w->do('warehouse_worker', 'arrivePackage', $shipment, '70001');
        $rows = $overview->shipments($user);
        Assert::same([$shipment], array_column($rows, 'id'));
        Assert::same([[$t2, 1, 0]], array_map(
            static fn (array $n): array => [$n['owner_id'], $n['package_count'], $n['arrived_count']],
            $rows[0]['notices'],
        ));
        [$own, $foreign] = [$w->column('SELECT id FROM inbound_packages WHERE owner_id = ?', [$t2])[0], $w->column('SELECT id FROM inbound_packages WHERE owner_id = ?', [$t1])[0]];
        $differences = $overview->differences($user, $shipment);
        Assert::same([[$own], [], []], [array_column($differences['missing_packages'], 'id'), $differences['lines'], $differences['unknown_goods']]);
        Assert::same(10, $overview->package($user, $own)['items'][0]['expected_quantity']);
        Assert::notContains('70001', json_encode([$rows, $differences]));
        // A puszta „T1” az időpontokra (…T10:15:00Z) is illeszkedne.
        Assert::notContains('T1 Kital', json_encode([$rows, $differences]));
        Assert::notContains('"T1"', json_encode([$rows, $differences]));
        foreach (['package', 'receipts'] as $method) {
            Assert::fails(ErrorCode::PackageNotFound, static fn (): array => $overview->{$method}($user, $foreign));
        }
        Assert::same(2, count($overview->shipments($w->actor('auditor'))));
    });

    $suite->integration('AC-76 Idegen avizó, kolli, szállítmány és fájl nem található, a nem létezővel azonos válasszal', static function (World $w) use ($shared): void {
        [$t1] = $shared($w);
        $overview = $w->services->inbound->overview;
        $stranger = $w->actorOf('owner_user', $w->owner('T3'));
        $nobody = $w->actorOf('owner_user');
        Assert::same([[], [], [], []], [
            $overview->shipments($stranger), $overview->files($stranger), $overview->shipments($nobody), $overview->files($nobody),
        ]);
        $ids = [
            'notice' => [ErrorCode::NoticeNotFound, $w->column('SELECT id FROM inbound_notices')[0]],
            'package' => [ErrorCode::PackageNotFound, $w->column('SELECT id FROM inbound_packages')[0]],
            'receipts' => [ErrorCode::PackageNotFound, $w->column('SELECT id FROM inbound_packages')[0]],
            'differences' => [ErrorCode::ShipmentNotFound, $w->column('SELECT id FROM inbound_shipments')[0]],
            'fileErrors' => [ErrorCode::FileNotFound, $w->inbox()->file()['id']],
        ];
        foreach ($ids as $method => [$code, $id]) {
            $foreign = Assert::fails($code, static fn (): array => $overview->{$method}($stranger, $id));
            $missing = Assert::fails($code, static fn (): array => $overview->{$method}($stranger, 999_999_999));
            Assert::same([$missing->getMessage(), $missing->details], [$foreign->getMessage(), $foreign->details]);
            Assert::true($overview->{$method}($w->actorOf('owner_user', $t1), $id) !== null, 'A saját rekord olvasható.');
        }
        Assert::throws(ForbiddenException::class, static fn (): array => $overview->shipments(new App\Domain\User\Actor($w->userId(), [])));
    });

    $suite->integration('AC-87, AC-76 Közös fájl hibái: mindenki a saját sorait látja, az azonosíthatatlant csak a mindent látó', static function (World $w): void {
        [$t1, $t2] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments', [
            ';4;620EUR' => ';4,5;620EUR', ';10;1200' => ';10,5;1200', '10001;900220300116' => '99999;900220300116',
        ]));
        Assert::same(1, $w->inbox()->run()->failed);
        $id = $w->inbox()->file()['id'];
        $overview = $w->services->inbound->overview;
        $seen = static fn (?array $owners): array => array_values(array_unique(array_column($owners, 'owner_id')));
        foreach ([$t1, $t2] as $owner) {
            $user = $w->actorOf('owner_user', $owner);
            Assert::same([$owner], $seen($overview->fileErrors($user, $id)['errors']));
            [$file] = $overview->files($user, InboundFileStatus::Failed);
            Assert::same([$owner], array_column($file['owners'], 'id'));
        }
        $all = $overview->fileErrors($w->actor('warehouse_worker'), $id)['errors'];
        Assert::true(in_array(null, array_column($all, 'owner_id'), true), 'A tulajdonoshoz nem köthető hiba hiányzik.');
        $w->services->inbound->files->reject($w->actor('admin'), $id, 'T1 hibás adata');
        Assert::true(!array_key_exists('rejection_reason', $overview->files($w->actorOf('owner_user', $t2))[0]), 'Az indok látszik.');
        Assert::same('T1 hibás adata', $overview->files($w->actor('auditor'))[0]['rejection_reason']);
        Assert::same([], $overview->files($w->actor('auditor'), InboundFileStatus::Failed));
    });

    $suite->integration('AC-88 Az érték és a pénznem csak inbound.view_value joggal szerepel a válaszban', static function (World $w) use ($shared): void {
        [$t1, , $shipment] = $shared($w);
        $overview = $w->services->inbound->overview;
        [$package] = $w->column('SELECT id FROM inbound_packages ORDER BY id');
        $w->do('warehouse_worker', 'arrivePackage', $shipment, '70001');
        $lines = static fn ($actor): array => [
            ...$overview->package($actor, $package)['lines'], ...$overview->differences($actor, $shipment)['lines'],
        ];
        foreach (['warehouse_worker', 'trouble_shooter', 'warehouse_manager', 'auditor', 'owner_user'] as $role) {
            $actor = $w->actorOf($role, $t1);
            Assert::same(2, count($lines($actor)));
            foreach ($lines($actor) as $line) {
                Assert::same([], array_intersect(['value_amount', 'value_currency'], array_keys($line)));
            }
            $text = json_encode([$overview->package($actor, $package), $overview->notice($actor, $w->noticeOf($package)), $overview->shipments($actor)]);
            Assert::notContains('620', $text);
        }
        foreach (['purchaser', 'purchasing_manager', 'admin'] as $role) {
            Assert::same(['620.00', 'EUR'], [$lines($w->actorOf($role, $t1))[0]['value_amount'], $lines($w->actorOf($role, $t1))[0]['value_currency']]);
        }
    });

    $suite->integration('Kolli cikkenként összesítve, eltérések és a leltárra váró mennyiség nélküli átvett darab', static function (World $w): void {
        $owner = $w->owner('T1');
        [$first, $second] = [$w->stocked($owner, 'P-1', 'A', 1), $w->item($owner, 'P-2')];
        $w->location('R', 'RECEIVING');
        $id = $w->package($owner, [[$first, 4], [$second, 5], [$first, 3]]);
        $w->location('R2', 'RECEIVING');
        $w->do('warehouse_worker', 'receive', $id, 'P-2', 'R2', 5);
        $receipt = $w->do('warehouse_worker', 'receive', $id, 'P-1', 'R', 7)->receiptId;
        $overview = $w->services->inbound->overview;
        $worker = $w->actor('warehouse_worker');
        Assert::same([], $overview->differences($worker, $w->shipmentOf($id))['lines']);
        $w->do('warehouse_worker', 'putAway', 'R', 'P-1', 7, 'A');
        $w->do('trouble_shooter', 'correctReceipt', $receipt, 5, 'Elszámolás');
        $goods = $w->do('warehouse_worker', 'reportUnknownGoods', $w->noticeOf($id), 'Doboz', 1)->unknownGoodsId;

        $package = $overview->package($worker, $id);
        Assert::same([2, 3], [$package['received_line_count'], $package['line_count']]);
        Assert::same([['P-1', 2, 7, 5], ['P-2', 1, 5, 5]], array_map(
            static fn (array $i): array => [$i['item_number'], $i['line_count'], $i['expected_quantity'], $i['received_quantity']],
            $package['items'],
        ));
        $differences = $overview->differences($worker, $w->shipmentOf($id));
        Assert::same([['P-1', 3, 1, 2]], array_map(
            static fn (array $l): array => [$l['item_number'], $l['expected_quantity'], $l['received_quantity'], $l['count_pending_quantity']],
            $differences['lines'],
        ));
        Assert::same([$goods], array_column($differences['unknown_goods'], 'id'));
        Assert::same([$goods], array_column($overview->notice($worker, $w->noticeOf($id))['unknown_goods'], 'id'));
        Assert::same([['VALID', null], ['COUNT_REQUESTED', 5]], array_map(
            static fn (array $r): array => [$r['status'], $r['reported_quantity']],
            $overview->receipts($worker, $id),
        ));
    });

    foreach (['closeNotArrived', 'cancelShipment'] as $method) {
        $suite->integration("A közös szállítmány lezárásának megjegyzését csak a mindent látó kapja meg: {$method}", static function (World $w) use ($shared, $method): void {
            [$t1, $t2, $shipment] = $shared($w);
            $w->do('warehouse_manager', $method, $shipment, 'Titkos: T1 kamionja');
            $overview = $w->services->inbound->overview;
            $notice = $w->column('SELECT id FROM inbound_notices WHERE owner_id = ?', [$t2])[0];
            foreach (['owner_user', 'purchaser'] as $role) {
                $user = $w->actorOf($role, $t2);
                $answers = [$overview->shipments($user), $overview->notice($user, $notice), $overview->differences($user, $shipment)];
                Assert::notContains('Titkos', json_encode($answers));
                Assert::true(!array_key_exists('closing_note', $answers[1]), 'A megjegyzés kulcsa is kimarad.');
            }
            Assert::same('Titkos: T1 kamionja', $overview->notice($w->actor('auditor'), $notice)['closing_note']);
            foreach ($w->column('SELECT content FROM outbox_messages') as $content) {
                Assert::notContains('Titkos', $content);
            }
        });
    }

    $suite->integration('Leltárra váró sérült darab a felületen is levonva, a visszajelzéssel azonosan', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('R', 'RECEIVING');
        $w->location('Z', 'BLOCKED');
        $id = $w->package($owner, [[$item, 4], [$item, 6]]);
        $damaged = StockStatus::Damaged;
        $receipt = $w->do('warehouse_worker', 'receive', $id, 'P-1', 'R', 10, $damaged)->receiptId;
        $task = $w->do('trouble_shooter', 'startBlock', 'R', 'P-1', $damaged, 10, 'Z', $damaged)->taskId;
        $w->do('warehouse_worker', 'confirmBlock', $task, 'Z');
        $w->do('trouble_shooter', 'correctReceipt', $receipt, 3, 'Elszámolás', 'Z');
        $overview = $w->services->inbound->overview;
        $worker = $w->actor('warehouse_worker');
        $amounts = static fn (array $lines): array => array_map(
            static fn (array $l): array => [$l['received_quantity'], $l['damaged_quantity'], $l['on_hold_quantity']],
            $lines,
        );
        $package = $overview->package($worker, $id);
        Assert::same([[3, 3, 0], [0, 0, 0]], $amounts($package['lines']));
        Assert::same([[3, 3, 0]], $amounts($package['items']));
        Assert::same([[3, 3, 0], [0, 0, 0]], $amounts($overview->differences($worker, $w->shipmentOf($id))['lines']));
        $w->do('warehouse_worker', 'finishReceiving', $w->shipmentOf($id));
        $w->do('warehouse_manager', 'closeDiscrepancy', $w->noticeOf($id), 'Rendben');
        $content = $w->column('SELECT content FROM outbox_messages')[0];
        Assert::contains(';P-1;4;3;3;0;', $content);
        Assert::contains(';P-1;6;0;0;0;', $content);
    });

    $suite->integration('Lapozás és állapotszűrő; hibás lap elutasítva', static function (World $w): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        for ($i = 0; $i < 5; $i++) {
            $w->package($owner, [[$item, 1]], arrived: $i === 0);
        }
        $overview = $w->services->inbound->overview;
        $ids = static fn (?NoticeStatus $status, Page $page): array
            => array_column($overview->shipments($w->actor('auditor'), $status, $page), 'shipment_number');
        // A folyamatban lévő (SZ-1) elöl, azon belül a legújabb.
        Assert::same([['SZ-1', 'SZ-5'], ['SZ-2'], []], [$ids(null, new Page(1, 2)), $ids(null, new Page(3, 2)), $ids(null, new Page(4, 2))]);
        Assert::same(['SZ-1'], $ids(NoticeStatus::Receiving, new Page()));
        foreach ([[0, 50], [1, 0], [1, 201], [PHP_INT_MAX, 1]] as [$number, $size]) {
            Assert::fails(ErrorCode::InvalidInput, static fn (): Page => new Page($number, $size));
        }
    });
};
