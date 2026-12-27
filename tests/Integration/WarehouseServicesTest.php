<?php

declare(strict_types=1);

use App\Core\Request;
use App\Domain\Shared\RequestId;
use App\Domain\Stock\Reference;
use App\Domain\Stock\ReservationLine;
use App\Domain\User\Permission;
use App\Http\WarehouseServices;
use App\Interface\Outbox\OutboxServices;
use Tests\Support\Assert;
use Tests\Support\Inbox;
use Tests\Support\Suite;
use Tests\Support\World;

/** A raktári modulok a webalkalmazásban: bekötés, a hiányzó modulok helyettesítése, a válaszok időpontjai (spec-04, H1 és H8). */
return static function (Suite $suite): void {
    $id = static fn (): RequestId => new RequestId(preg_replace(
        '/\A(.{8})(.{4})(.{4})(.{4})(.{12})\z/',
        '$1-$2-$3-$4-$5',
        bin2hex(random_bytes(16)),
    ));
    /** Minden időpont mező értéke, bármilyen mélyen. @return list<array{string, string}> */
    $times = static function (array $data) use (&$times): array {
        $found = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $found = [...$found, ...$times($value)];
            } elseif (is_string($key) && preg_match('/_(at|until)\z/', $key) === 1 && $value !== null) {
                $found[] = [$key, $value];
            }
        }

        return $found;
    };

    $suite->integration('H1 A raktári modulok csak használatkor jönnek létre, és a partnerek titkát nem kapják meg', static function (World $w): void {
        $web = $w->web();
        // Interfész-beállítás nélkül a modul nem építhető fel, a belépőoldal mégis működik.
        $http = $web->services(['interface' => null]);
        Assert::same(200, $http->kernel->handle(new Request('GET', '/login'))->status);
        Assert::throws(Throwable::class, static fn (): OutboxServices => $http->warehouse->outbox());

        $warehouse = $web->services(['interface' => ['secrets' => ['partner' => ['password' => 'nagyon-titkos']]]])->warehouse;
        foreach (['stock', 'inbound', 'outbox'] as $module) {
            Assert::same($warehouse->{$module}(), $warehouse->{$module}(), $module);
        }
        Assert::notContains('nagyon-titkos', print_r($warehouse, true));
        // A var_export a rejtett tulajdonságokat is kiírja.
        Assert::notContains('nagyon-titkos', var_export([$warehouse->outbox(), $warehouse->inbound()], true));
        Assert::true($web->http->warehouse instanceof WarehouseServices, 'A vezérlőknek nem adható át.');
    });

    $suite->integration('H1 A bekötött modulokkal átvétel, készletre vétel és áthelyezés könyvelhető', static function (World $w) use ($id): void {
        $warehouse = $w->web()->http->warehouse;
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 3);
        $w->location('R', 'RECEIVING');
        $w->location('B');
        $package = $w->package($owner, [[$item, 4]], arrived: false);
        $number = $w->column('SELECT package_number FROM inbound_packages WHERE id = ?', [$package])[0];
        $worker = $w->actor('warehouse_worker');
        $movements = $warehouse->stock()->movements;
        $warehouse->inbound()->receiving->arrivePackage($worker, $id(), $w->shipmentOf($package), $number);
        $movements->receive($worker, $id(), $package, 'P-1', 'R', 4);
        Assert::same(1, $warehouse->inbound()->overview->package($worker, $package)['received_line_count']);

        $task = $movements->startTransfer($w->actor('trouble_shooter'), $id(), $item, 'B')->taskId;
        $movements->pickUpTransfer($worker, $id(), $task, 'A');
        $movements->confirmTransfer($worker, $id(), $task, 'A', 'P-1', 'B', true);
        Assert::same([3], $w->column("SELECT s.quantity FROM stock s JOIN locations l ON l.id = s.location_id WHERE l.barcode = 'B'"));
    });

    $suite->integration('H1 Rendelési modul nélkül a foglalás és a feloldása hibával visszagördül, nem vész el csendben', static function (World $w) use ($id): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 5, reserved: 2);
        $movements = $w->web()->http->warehouse->stock()->movements;
        $actor = $w->actor('order');
        Assert::true($actor->can(Permission::StockReserve), 'A jogosultság nem lehet az elutasítás oka.');
        $before = $w->snapshot();
        foreach (['reserve', 'releaseReservation'] as $method) {
            $e = Assert::throws(LogicException::class, static fn (): object => $movements->{$method}(
                $actor, $id(), $owner, new Reference('ORDER', 1), [new ReservationLine($item, 1)],
            ));
            Assert::contains('rendelési modul', $e->getMessage());
        }
        $w->assertUnchanged($before, 'A foglalás nyomot hagyott');
    });

    $suite->integration('AC-125 A beérkeztetési és küldési lekérdezések minden időpontja ISO UTC alakú', static function (World $w) use ($times): void {
        $web = $w->web();
        [$t1] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments'));
        $w->inbox()->put('hibas.csv', Inbox::fixture('colli_list_two_shipments', [';4;620EUR' => ';4,5;620EUR']));
        $w->inbox()->run();
        $w->location('R', 'RECEIVING');
        $item = $w->item($t1, 'P-IDO');
        $package = $w->package($t1, [[$item, 5]]);
        $receipt = $w->do('warehouse_worker', 'receive', $package, 'P-IDO', 'R', 3)->receiptId;
        $w->do('trouble_shooter', 'correctReceipt', $receipt, 2, 'Elírás');
        $w->do('warehouse_worker', 'reportUnknownGoods', $notice = $w->noticeOf($package), 'Doboz', 1);
        $goods = $w->column('SELECT id FROM inbound_unknown_goods')[0];
        $w->do('trouble_shooter', 'resolveUnknownGoods', $goods, 'Rendezve');
        $w->do('warehouse_worker', 'finishReceiving', $w->shipmentOf($package));
        $w->do('warehouse_manager', 'closeDiscrepancy', $notice, 'Rendben');

        $admin = $w->actor('admin');
        $overview = $web->http->warehouse->inbound()->overview;
        $files = $overview->files($admin);
        $answers = [
            $shipments = $overview->shipments($admin), $overview->notice($admin, $notice), $overview->package($admin, $package),
            $overview->receipts($admin, $package), $overview->differences($admin, $w->shipmentOf($package)), $files,
            ...array_map(static fn (array $file): array => $overview->fileErrors($admin, $file['id']), $files),
            $web->http->warehouse->outbox()->messages->problems($admin),
        ];
        $found = $times($answers);
        foreach ($found as [$key, $value]) {
            Assert::true(preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $value) === 1, "{$key}: {$value}");
        }
        $names = array_values(array_unique(array_column($found, 0)));
        sort($names);
        Assert::same(
            ['arrived_at', 'closed_at', 'corrected_at', 'created_at', 'finished_at', 'next_attempt_at', 'received_at', 'reported_at'],
            $names,
            'Az ellenőrzött mezők',
        );
        // Nyers adatbázis-alakú időpont más nevű mezőben sem maradhat; a dátum dátum marad.
        Assert::true(preg_match('/\d{4}-\d\d-\d\d \d\d:\d\d/', json_encode($answers, JSON_THROW_ON_ERROR)) === 0, 'Nyers időpont a válaszban.');
        $dates = array_filter(array_column($shipments, 'departed_on'));
        Assert::true($dates !== [], 'Nincs dátum a mintában.');
        foreach ($dates as $date) {
            Assert::true(preg_match('/\A\d{4}-\d\d-\d\d\z/', $date) === 1, $date);
        }
        $created = $w->column("SELECT DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%sZ') FROM inbound_notices WHERE id = ?", [$notice])[0];
        Assert::same($created, $overview->notice($admin, $notice)['created_at']);
    });

    $suite->integration('AC-125 Az időpont oszlopok neve _at vagy _until végű, a dátumoké nem', static function (World $w): void {
        $columns = $w->rows("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) AS name, DATA_TYPE AS type FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()");
        foreach ($columns as $column) {
            Assert::same(
                in_array($column['type'], ['datetime', 'timestamp'], true),
                preg_match('/_(at|until)\z/', $column['name']) === 1,
                $column['name'],
            );
        }
        Assert::true(count($columns) > 100, 'Hiányzó oszloplista.');
    });
};
