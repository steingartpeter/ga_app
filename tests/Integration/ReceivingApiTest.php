<?php

declare(strict_types=1);

use App\Core\Response;
use App\Core\Route;
use App\Domain\User\Permission;
use Tests\Support\Assert;
use Tests\Support\Browser;
use Tests\Support\Call;
use Tests\Support\Suite;
use Tests\Support\World;

/** Az átvétel végpontjai a teljes webalkalmazáson át (spec-04, M1–M4; docs/api.md, „Átvétel”). Minden adat kitalált. */
return static function (Suite $suite): void {
    $login = static function (World $w, string $role, int ...$owners): Browser {
        $w->web()->account("u.{$role}", [$role], $owners);

        return $w->web()->loggedIn("u.{$role}", 'mobile');
    };
    /** Írás új vagy megadott kérésazonosítóval. */
    $write = static fn (Browser $b, string $url, array $body = [], ?string $id = null): Response
        => $b->post($url, ['request_id' => $id ?? Call::newRequestId()->value] + $body);
    $receipt = static fn (string $code, int $quantity, array $changes = []): array => $changes + [
        'item_code' => $code, 'location' => 'R', 'quantity' => $quantity, 'status' => 'AVAILABLE', 'surplus_confirmed' => false,
    ];
    /** További kolli az első szállítmányán; a tételei cikk és várt mennyiség párok. */
    $extraPackage = static function (World $w, int $package, string $number, array $lines = []): int {
        $w->sql(
            "INSERT INTO inbound_packages (notice_id, owner_id, invoice_id, package_number, sequence_number, origin)
             SELECT notice_id, owner_id, invoice_id, ?, 1, 'ADVISED' FROM inbound_packages WHERE id = ?",
            [$number, $package],
        );
        $id = $w->column('SELECT MAX(id) FROM inbound_packages')[0];
        foreach ($lines as $index => [$item, $expected]) {
            $w->sql(
                "INSERT INTO inbound_lines (package_id, owner_id, item_id, origin, purchase_order_number,
                     purchase_order_line, expected_quantity, value_amount, value_currency)
                 SELECT id, owner_id, ?, 'ADVISED', '4500000002', ?, ?, 12.50, 'EUR' FROM inbound_packages WHERE id = ?",
                [$item, (string) ($index + 1), $expected, $id],
            );
        }

        return $id;
    };
    /** Második tulajdonos avizója az első kolli szállítmányán, egy kollival. @return array{int, int} avizó, kolli */
    $sharedNotice = static function (World $w, int $package, int $owner, string $number): array {
        $w->sql(
            'INSERT INTO inbound_notices (shipment_id, shipment_number, owner_id, status)
             SELECT shipment_id, shipment_number, ?, status FROM inbound_notices WHERE id = ?',
            [$owner, $w->noticeOf($package)],
        );
        $notice = $w->column('SELECT MAX(id) FROM inbound_notices')[0];
        $w->sql(
            "INSERT INTO inbound_packages (notice_id, owner_id, package_number, origin) VALUES (?, ?, ?, 'UNADVISED')",
            [$notice, $owner, $number],
        );

        return [$notice, $w->column('SELECT MAX(id) FROM inbound_packages')[0]];
    };
    /** A tulajdonosi felhasználó a tesztben átvehet: így a korlátozott láthatóság HTTP-n át is vizsgálható. */
    $withLimitedReceiver = static function (World $w, callable $body): void {
        $codes = "('receipt.confirm', 'inbound.authorize')";
        $w->sql("INSERT INTO role_permissions SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'owner_user' AND p.code IN {$codes}");
        try {
            $body();
        } finally {
            $w->sql("DELETE rp FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id
                WHERE r.code = 'owner_user' AND p.code IN {$codes}");
        }
    };
    /** Az átvétel végpontjai. @return list<Route> */
    $routes = static fn (World $w): array => array_values(array_filter(
        $w->web()->http->router->routes(),
        static fn (Route $r): bool => preg_match('~\A/api/(shipments|packages|notices)~', $r->pattern) === 1,
    ));

    // ---------------------------------------------------------------- Olvasás

    $suite->integration('H4 Szállítmánylista: több állapot, folyamatban lévő elöl, összdarabszám, lapozás', static function (World $w) use ($login): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        foreach ([true, false, true, false, false] as $arrived) {
            $packages[] = $w->package($owner, [[$item, 1]], $arrived);
        }
        $w->do('warehouse_manager', 'cancelShipment', $w->shipmentOf($packages[4]), 'Téves');
        $b = $login($w, 'warehouse_worker');
        $list = static fn (string $query): array => Browser::data($b->get("/api/shipments{$query}"));
        $numbers = static fn (string $query): array => array_column($list($query)['shipments'], 'shipment_number');

        Assert::same(['SZ-3', 'SZ-1', 'SZ-5', 'SZ-4', 'SZ-2'], $numbers(''));
        Assert::same(['SZ-3', 'SZ-1', 'SZ-4', 'SZ-2'], $numbers('?status=ANNOUNCED,RECEIVING'));
        Assert::same(['SZ-5'], $numbers('?status=CANCELLED'));
        $page = $list('?status=ANNOUNCED,RECEIVING&page=2&size=3');
        Assert::same([['SZ-2'], 2, 3, 4], [array_column($page['shipments'], 'shipment_number'), $page['page'], $page['size'], $page['total']]);
        Assert::same([[], 5], [$list('?page=9')['shipments'], $list('?page=9')['total']]);
        foreach (['status=X' => 'status', 'status=RECEIVING,' => 'status', 'status[]=RECEIVING' => 'status', 'page=x' => 'page'] as $query => $field) {
            Assert::same($field, Browser::error($b->get("/api/shipments?{$query}"), 422, 'INVALID_INPUT')['details']['field'], $query);
        }
        foreach (['page=0', 'size=201'] as $query) {
            Browser::error($b->get("/api/shipments?{$query}"), 422, 'INVALID_INPUT');
        }
    });

    $suite->integration('H4 Keresés a szállítmányazonosítóra és a rendszámra; a LIKE különleges karakterei szó szerint', static function (World $w) use ($login): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        foreach (['ABC-123', 'A%C-9', 'A_C-8', 'A\\C-7', "O'C-6"] as $plate) {
            $w->sql('UPDATE inbound_shipments SET vehicle_plate = ? WHERE id = ?', [$plate, $w->shipmentOf($w->package($owner, [[$item, 1]], false))]);
        }
        $b = $login($w, 'warehouse_worker');
        $found = static function (string $q) use ($b): array {
            $data = Browser::data($b->get('/api/shipments?q=' . rawurlencode($q)));
            Assert::same(count($data['shipments']), $data['total'], "Összdarabszám: {$q}");

            return array_column($data['shipments'], 'shipment_number');
        };
        foreach (['abc' => 'SZ-1', '%' => 'SZ-2', '_' => 'SZ-3', '\\' => 'SZ-4', "'" => 'SZ-5', 'z-5' => 'SZ-5'] as $q => $expected) {
            Assert::same([$expected], $found($q), $q);
        }
        Assert::same(5, count($found('sz-')), 'A kis- és nagybetű nem számít.');
        Assert::same([], $found('nincs ilyen'));
        // A keresés és az állapot együtt szűkít.
        Assert::same(0, Browser::data($b->get('/api/shipments?q=abc&status=RECEIVING'))['total']);
    });

    $suite->integration('AC-125, AC-135 Minden válasz a leírt mezőket adja, tételérték és pénznem nélkül, ISO időponttal, értékolvasó joggal is', static function (World $w) use ($login, $write, $receipt, $extraPackage, $routes): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $other = $w->item($owner, 'P-2');
        $w->item($owner, 'P-3');
        $w->location('R', 'RECEIVING');
        $package = $w->package($owner, [[$item, 4], [$item, 3]], arrived: false);
        $missing = $extraPackage($w, $package, 'K-HIANY', [[$other, 5]]);
        [$shipment, $notice] = [$w->shipmentOf($package), $w->noticeOf($package)];
        $w->sql('UPDATE inbound_lines SET value_amount = 98765.43');
        $b = $login($w, 'admin');
        Assert::true($w->actor('admin')->can(Permission::InboundViewValue), 'A teszt értékolvasó jogot feltételez.');
        // Az adminnak nincs inbound.authorize joga; a felvétel a jogosulté.
        $authorized = $login($w, 'trouble_shooter');

        $answers = [];
        $call = static function (Browser $by, string $method, string $pattern, int $id, array $body = [], string $query = '') use (&$answers, $write): array {
            $url = str_replace('{id}', (string) $id, $pattern);
            $response = $method === 'GET' ? $by->get($url . $query) : $write($by, $url, $body);
            $answers["{$method} {$pattern}"] = $response->body;

            return Browser::data($response);
        };
        $call($b, 'POST', '/api/shipments/{id}/arrivals', $shipment, ['package_number' => 'K-1']);
        $call($b, 'POST', '/api/packages/{id}/undo-arrival', $package);
        $call($b, 'POST', '/api/shipments/{id}/arrivals', $shipment, ['package_number' => 'K-1']);
        $booked = $call($b, 'POST', '/api/packages/{id}/receipts', $package, $receipt('P-1', 5));
        $line = $call($authorized, 'POST', '/api/packages/{id}/lines', $package, ['item_code' => 'P-2']);
        $added = $call($authorized, 'POST', '/api/notices/{id}/packages', $notice, ['package_number' => 'K-UJ', 'item_codes' => ['P-3']]);
        $goods = $call($b, 'POST', '/api/notices/{id}/unknown-goods', $notice, ['description' => 'Doboz', 'quantity' => 2, 'package_id' => $package]);
        $list = $call($b, 'GET', '/api/shipments', 0);
        $detail = $call($b, 'GET', '/api/shipments/{id}', $shipment);
        $differences = $call($b, 'GET', '/api/shipments/{id}/differences', $shipment);
        $one = $call($b, 'GET', '/api/packages/{id}', $package);
        $scanned = $call($b, 'GET', '/api/packages/{id}/item', $package, query: '?code=P-1');
        $receipts = $call($b, 'GET', '/api/packages/{id}/receipts', $package);
        $call($b, 'POST', '/api/shipments/{id}/finish', $shipment);

        $expected = array_map(static fn (Route $r): string => "{$r->method} {$r->pattern}", $routes($w));
        sort($expected);
        ksort($answers);
        Assert::same($expected, array_keys($answers), 'Minden végpont válasza ellenőrzött');
        foreach ($answers as $name => $body) {
            foreach (['98765', 'EUR', 'value_', 'closing_note', '4500000'] as $hidden) {
                Assert::notContains($hidden, $body, $name);
            }
            Assert::true(preg_match('/\d{4}-\d\d-\d\d \d\d:/', $body) === 0, "{$name}: nyers időpont");
            preg_match_all('/"\w+_at":"([^"]*)"/', $body, $times);
            foreach ($times[1] as $time) {
                Assert::true(preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $time) === 1, "{$name}: {$time}");
            }
        }

        $shipmentKeys = ['id', 'shipment_number', 'source', 'carrier_name', 'vehicle_plate', 'departed_on', 'created_at', 'notices'];
        $packageKeys = ['id', 'notice_id', 'owner_id', 'owner_name', 'package_number', 'package_type', 'origin', 'status', 'arrived_at', 'line_count', 'received_line_count', 'has_receipts'];
        $itemKeys = ['item_id', 'item_number', 'item_name', 'item_status', 'origin', 'line_count', 'expected_quantity', 'received_quantity', 'damaged_quantity', 'on_hold_quantity'];
        $lineKeys = ['id', 'notice_id', 'package_id', 'package_number', 'item_number', 'item_name', 'origin', 'expected_quantity', 'received_quantity', 'damaged_quantity', 'on_hold_quantity'];
        Assert::same(['shipments', 'page', 'size', 'total'], array_keys($list));
        Assert::same($shipmentKeys, array_keys($list['shipments'][0]));
        Assert::same(['id', 'owner_id', 'owner_code', 'owner_name', 'status', 'package_count', 'arrived_count'], array_keys($list['shipments'][0]['notices'][0]));
        Assert::same([...$shipmentKeys, 'packages'], array_keys($detail));
        Assert::same($packageKeys, array_keys($detail['packages'][0]));
        Assert::same([...$packageKeys, 'shipment_id', 'shipment_number', 'notice_status', 'invoice_number', 'items'], array_keys($one));
        Assert::same($itemKeys, array_keys($one['items'][0]));
        Assert::same($one['items'][0], $scanned, 'A beolvasott cikk ugyanaz az elem.');
        Assert::same(['missing_packages', 'packages_without_stock', 'lines', 'unknown_goods'], array_keys($differences));
        Assert::same($packageKeys, array_keys($differences['missing_packages'][0]));
        Assert::same($lineKeys, array_keys($differences['lines'][0]));
        Assert::same(['id', 'notice_id', 'package_id', 'description', 'quantity', 'reported_at'], array_keys($differences['unknown_goods'][0]));
        Assert::same(
            ['id', 'item_id', 'item_number', 'quantity', 'status', 'stock_status', 'location', 'received_by', 'received_at', 'corrected_at', 'correction_reason', 'reported_quantity', 'replacement_receipt_id'],
            array_keys($receipts['receipts'][0]),
        );
        Assert::same(['shipment_id', 'notices', 'package_ids', 'line_id', 'unknown_goods_id'], array_keys($added));

        // A mezők értéke a rögzített adat.
        Assert::same(['T1 Kitalált Kft.', 'RECEIVING', 'SZ-1', 'SZLA-1', $shipment], [$one['owner_name'], $one['notice_status'], $one['shipment_number'], $one['invoice_number'], $one['shipment_id']]);
        Assert::same([$booked['receipt_id'], 'u.admin neve', 'R'], [$receipts['receipts'][0]['id'], $receipts['receipts'][0]['received_by'], $receipts['receipts'][0]['location']]);
        Assert::same([[$notice, 'RECEIVING']], array_map(static fn (array $n): array => [$n['id'], $n['status']], $goods['notices']));
        Assert::same([$missing, $added['package_ids'][0]], array_column($differences['missing_packages'], 'id'));
        Assert::true(in_array($line['line_id'], array_column($differences['lines'], 'id'), true), 'A felvett tétel eltérés.');
    });

    $suite->integration('H4 A has_receipts pontosan a visszavonás feltétele, javított és leltárra váró átvételnél is', static function (World $w) use ($login, $write): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 1);
        $w->location('R', 'RECEIVING');
        $received = static function () use ($w, $owner, $item): array {
            $package = $w->package($owner, [[$item, 5]]);

            return [$package, $w->do('warehouse_worker', 'receive', $package, 'P-1', 'R', 5)->receiptId];
        };
        $cases = ['könyvelés nélkül' => [$w->package($owner, [[$item, 5]]), false]];
        [$package] = $received();
        $cases['könyvelve'] = [$package, true];
        [$package, $id] = $received();
        $w->do('trouble_shooter', 'correctReceipt', $id, 0, 'Tévedés');
        $cases['nullára javítva'] = [$package, false];
        $w->do('warehouse_worker', 'putAway', 'R', 'P-1', 5, 'A');
        [$package, $id] = $received();
        $w->do('warehouse_worker', 'putAway', 'R', 'P-1', 5, 'A');
        $w->do('trouble_shooter', 'correctReceipt', $id, 0, 'Tévedés');
        $cases['leltárra vár, a felületen nulla átvett darabbal'] = [$package, true];

        $b = $login($w, 'warehouse_worker');
        foreach ($cases as $name => [$package, $hasReceipts]) {
            $shown = Browser::data($b->get("/api/packages/{$package}"));
            Assert::same($hasReceipts, $shown['has_receipts'], $name);
            Assert::same($hasReceipts, Browser::data($b->get("/api/shipments/{$w->shipmentOf($package)}"))['packages'][0]['has_receipts'], $name);
            $response = $write($b, "/api/packages/{$package}/undo-arrival");
            $hasReceipts ? Browser::error($response, 409, 'PACKAGE_HAS_RECEIPTS') : Browser::data($response);
        }
    });

    $suite->integration('H5, AC-129, AC-131 A beolvasott kód feloldása a készletre vétellel azonos', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $w->location('R', 'RECEIVING');
        $a = $w->item($owner, 'P-A', '111');
        $b1 = $w->item($owner, 'P-B', '222');
        $w->item($owner, '222');
        $d = $w->item($owner, 'P-D', '333');
        $e = $w->item($owner, '333');
        $w->item($owner, 'P-F', '444');
        $foreign = $w->owner('T2');
        $w->item($foreign, 'P-IDEGEN', '555');
        $package = $w->package($owner, [[$a, 4], [$b1, 9], [$a, 3], [$d, 1], [$e, 1]]);
        $b = $login($w, 'warehouse_worker');
        $scan = static fn (string $code): Response => $b->get("/api/packages/{$package}/item?code=" . rawurlencode($code));

        // Egy helyen egy cikk állhat, ezért a P-B és az elutasítandó kódok külön helyre mennek.
        $w->location('R2', 'RECEIVING');
        $w->location('R3', 'RECEIVING');
        // A 222 a P-B vonalkódja és egy a kolliban nem szereplő cikk száma: a kolli cikke a nyertes.
        foreach (['P-A' => $a, 'p-a' => $a, '111' => $a, ' 111 ' => $a, '222' => $b1] as $code => $item) {
            $code = (string) $code;
            Assert::same($item, Browser::data($scan($code))['item_id'], $code);
            Assert::same($item, Browser::data($write($b, "/api/packages/{$package}/receipts", $receipt($code, 1, ['location' => $item === $a ? 'R' : 'R2'])))['item_id'], $code);
        }
        $shown = Browser::data($scan('P-A'));
        Assert::same([2, 7, 4], [$shown['line_count'], $shown['expected_quantity'], $shown['received_quantity']]);

        $before = $w->snapshot();
        $refused = [
            '333' => ['ITEM_AMBIGUOUS', null],
            '444' => ['ITEM_NOT_ON_NOTICE', ['known_item' => true, 'item_number' => 'P-F', 'item_name' => 'Próbacikk']],
            'P-NINCS' => ['ITEM_NOT_ON_NOTICE', ['known_item' => false]],
            // Másik tulajdonos cikke ismeretlennek számít.
            '555' => ['ITEM_NOT_ON_NOTICE', ['known_item' => false]],
        ];
        foreach ($refused as $code => [$error, $details]) {
            $read = Browser::error($scan((string) $code), 409, $error);
            $booking = Browser::error($write($b, "/api/packages/{$package}/receipts", $receipt((string) $code, 1, ['location' => 'R3'])), 409, $error);
            Assert::same($details, $read['details'] ?? null, (string) $code);
            Assert::same([$booking['message'], $booking['details']['known_item'] ?? null], [$read['message'], $read['details']['known_item'] ?? null], (string) $code);
        }
        Assert::same('code', Browser::error($b->get("/api/packages/{$package}/item"), 422, 'INVALID_INPUT')['details']['field']);
        Browser::error($scan(str_repeat('9', 65)), 422, 'INVALID_INPUT');
        $w->assertUnchanged($before, 'Az elutasított beolvasás változást hagyott');
    });

    $suite->integration('AC-133 Más által megkezdett kolli: 8/12 haladás, a korábbi könyvelésekkel, folytatható', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $w->location('R', 'RECEIVING');
        for ($i = 1; $i <= 12; $i++) {
            $lines[] = [$w->item($owner, "P-{$i}"), 2];
            $w->location("R-{$i}", 'RECEIVING');
        }
        $package = $w->package($owner, $lines);
        $first = $login($w, 'warehouse_worker');
        for ($i = 1; $i <= 8; $i++) {
            Browser::data($write($first, "/api/packages/{$package}/receipts", $receipt("P-{$i}", 2, ['location' => "R-{$i}"])));
        }
        // A részben átvett tétel még nem kész.
        Browser::data($write($first, "/api/packages/{$package}/receipts", $receipt('P-9', 1, ['location' => 'R-9'])));
        $second = $login($w, 'warehouse_manager');
        $shown = Browser::data($second->get("/api/packages/{$package}"));
        Assert::same([12, 8, 12], [$shown['line_count'], $shown['received_line_count'], count($shown['items'])]);
        $receipts = Browser::data($second->get("/api/packages/{$package}/receipts"))['receipts'];
        Assert::same([9, ['u.warehouse_worker neve']], [count($receipts), array_values(array_unique(array_column($receipts, 'received_by')))]);
        Browser::data($write($second, "/api/packages/{$package}/receipts", $receipt('P-9', 1, ['location' => 'R-9'])));
        Assert::same(9, Browser::data($first->get("/api/packages/{$package}"))['received_line_count']);
    });

    // ---------------------------------------------------------------- Írás

    $suite->integration('AC-126, AC-127 A kolli egyszer válik átvetté; másik szállítmány kollija nem', static function (World $w) use ($login, $write): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        [$package, $other] = [$w->package($owner, [[$item, 1]], false), $w->package($owner, [[$item, 1]], false)];
        $shipment = $w->shipmentOf($package);
        $b = $login($w, 'warehouse_worker');
        $url = "/api/shipments/{$shipment}/arrivals";
        $id = Call::newRequestId()->value;
        $result = Browser::data($write($b, $url, ['package_number' => 'K-1'], $id));
        Assert::same(
            ['shipment_id' => $shipment, 'notices' => [['id' => $w->noticeOf($package), 'status' => 'RECEIVING']], 'package_ids' => [$package], 'line_id' => null, 'unknown_goods_id' => null],
            $result,
        );
        $before = $w->snapshot();
        Assert::same($result, Browser::data($write($b, $url, ['package_number' => 'K-1'], $id)), 'Ismételt kérés');
        Assert::same(['package_id' => $package], Browser::error($write($b, $url, ['package_number' => 'K-1']), 409, 'PACKAGE_ALREADY_ARRIVED')['details']);
        foreach (['K-2', 'k-1', 'K-NINCS'] as $number) {
            Browser::error($write($b, $url, ['package_number' => $number]), 404, 'PACKAGE_NOT_FOUND');
        }
        $w->assertUnchanged($before, 'Az elutasított beolvasás változást hagyott');
        Assert::same(['EXPECTED'], $w->column('SELECT status FROM inbound_packages WHERE id = ?', [$other]));

        $w->do('warehouse_manager', 'cancelShipment', $w->shipmentOf($other), 'Téves');
        Browser::error($write($b, "/api/shipments/{$w->shipmentOf($other)}/arrivals", ['package_number' => 'K-2']), 409, 'NOTICE_STATUS_NOT_ALLOWED');
    });

    $suite->integration('AC-128 Az egyetlen átvett kolli visszavonása után a szállítmány újra várt; könyvelés után elutasított', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $w->location('R', 'RECEIVING');
        $package = $w->package($owner, [[$w->item($owner, 'P-1'), 5]], false);
        $shipment = $w->shipmentOf($package);
        $b = $login($w, 'warehouse_worker');
        $arrive = static fn (): array => Browser::data($write($b, "/api/shipments/{$shipment}/arrivals", ['package_number' => 'K-1']));
        Browser::error($write($b, "/api/packages/{$package}/undo-arrival"), 409, 'NOTICE_STATUS_NOT_ALLOWED');
        $arrive();
        Assert::same('ANNOUNCED', Browser::data($write($b, "/api/packages/{$package}/undo-arrival"))['notices'][0]['status']);
        $shown = Browser::data($b->get("/api/shipments/{$shipment}"));
        Assert::same(['ANNOUNCED', 0, 'EXPECTED', null], [$shown['notices'][0]['status'], $shown['notices'][0]['arrived_count'], $shown['packages'][0]['status'], $shown['packages'][0]['arrived_at']]);
        // Várt kollira nem könyvelhető.
        Browser::error($write($b, "/api/packages/{$package}/receipts", $receipt('P-1', 5)), 409, 'PACKAGE_NOT_ARRIVED');
        $arrive();
        Browser::data($write($b, "/api/packages/{$package}/receipts", $receipt('P-1', 5)));
        $before = $w->snapshot();
        Browser::error($write($b, "/api/packages/{$package}/undo-arrival"), 409, 'PACKAGE_HAS_RECEIPTS');
        $w->assertUnchanged($before, 'Az elutasított visszavonás változást hagyott');
    });

    $suite->integration('AC-118, AC-130 Azonos kérés egyszer könyvel; a többlet csak új azonosítóval megerősítve', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('R', 'RECEIVING');
        $package = $w->package($owner, [[$item, 60], [$item, 40]]);
        $b = $login($w, 'warehouse_worker');
        $url = "/api/packages/{$package}/receipts";
        $id = Call::newRequestId()->value;
        $first = Browser::data($write($b, $url, $receipt('P-1', 90), $id));
        Assert::same($first, Browser::data($write($b, $url, $receipt('P-1', 90), $id)), 'Az ismétlés az eredeti választ adja.');
        Assert::same([1, [90, 0]], [$w->count('stock_operations', "movement_type = 'RECEIPT'"), $w->stock($item, 'R')]);
        Assert::same(
            [$owner, $item, 90, 'AVAILABLE', null],
            [$first['owner_id'], $first['item_id'], $first['quantity'], $first['stock_status'], $first['task_id']],
        );
        Browser::error($write($b, $url, $receipt('P-1', 1), $id), 409, 'REQUEST_ID_REUSED');

        $before = $w->snapshot();
        $surplus = Call::newRequestId()->value;
        $error = Browser::error($write($b, $url, $receipt('P-1', 15), $surplus), 409, 'SURPLUS_NOT_CONFIRMED');
        Assert::same(['expected' => 100, 'received' => 90, 'total' => 105], $error['details']);
        $w->assertUnchanged($before, 'A megerősítetlen többlet változást hagyott');
        Browser::data($write($b, $url, $receipt('P-1', 15, ['surplus_confirmed' => true])));
        Assert::same([2, [105, 0]], [$w->count('stock_operations', "movement_type = 'RECEIPT'"), $w->stock($item, 'R')]);
        Assert::same([105], array_map(intval(...), $w->column('SELECT SUM(quantity) FROM stock_movements WHERE item_id = ?', [$item])), 'A készlet a mozgások összege');
        Assert::same(105, Browser::data($b->get("/api/packages/{$package}/item?code=P-1"))['received_quantity']);
    });

    $suite->integration('AC-132 Sérült és visszatartott áru: a válasz a tényleges állapotot adja', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $items = [$w->item($owner, 'P-1'), $w->item($owner, 'P-2')];
        $w->location('R', 'RECEIVING');
        $w->location('R2', 'RECEIVING');
        $w->location('A');
        $package = $w->package($owner, [[$items[0], 5], [$items[1], 5]]);
        $w->setItemStatus($items[1], 'DISCONTINUED');
        $b = $login($w, 'warehouse_worker');
        $url = "/api/packages/{$package}/receipts";
        Assert::same('DAMAGED', Browser::data($write($b, $url, $receipt('P-1', 2, ['status' => 'DAMAGED'])))['stock_status']);
        Assert::same('ON_HOLD', Browser::data($write($b, $url, $receipt('P-2', 3, ['location' => 'R2'])))['stock_status']);
        $shown = Browser::data($b->get("/api/packages/{$package}"))['items'];
        Assert::same([[2, 2, 0], [3, 0, 3]], array_map(
            static fn (array $i): array => [$i['received_quantity'], $i['damaged_quantity'], $i['on_hold_quantity']],
            $shown,
        ));
        Assert::same(['DAMAGED', 'ON_HOLD'], array_column(Browser::data($b->get($url))['receipts'], 'stock_status'));

        $before = $w->snapshot();
        foreach (['ON_HOLD', 'X', ''] as $status) {
            Browser::error($write($b, $url, $receipt('P-1', 1, ['status' => $status])), 422, 'INVALID_INPUT');
        }
        Browser::error($write($b, $url, $receipt('P-1', 1, ['location' => 'NINCS'])), 404, 'LOCATION_NOT_FOUND');
        Browser::error($write($b, $url, $receipt('P-1', 1, ['location' => 'A'])), 409, 'LOCATION_WRONG_TYPE');
        $w->assertUnchanged($before, 'Az elutasított készletre vétel változást hagyott');
    });

    $suite->integration('AC-155, AC-156 Más cikk helyére nem vehető át áru, a sérült darab a saját cikke mellé igen', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $items = [$w->item($owner, 'DEMO-100'), $w->item($owner, 'DEMO-200')];
        $w->location('R', 'RECEIVING');
        $w->location('R2', 'RECEIVING');
        $w->location('N', 'NEW_PART');
        $package = $w->package($owner, [[$items[0], 5], [$items[1], 5]]);
        $b = $login($w, 'warehouse_worker');
        $url = "/api/packages/{$package}/receipts";
        Browser::data($write($b, $url, $receipt('DEMO-100', 3)));
        $before = $w->snapshot();
        $id = Call::newRequestId()->value;
        $error = Browser::error($write($b, $url, $receipt('DEMO-200', 5), $id), 409, 'LOCATION_HAS_OTHER_ITEM');
        Assert::same('A(z) R helyen már más cikk áll: DEMO-100. Válasszon másik helyet.', $error['message']);
        Assert::same(['location' => 'R', 'item_number' => 'DEMO-100'], $error['details']);
        $w->assertUnchanged($before, 'Az elutasított készletre vétel változást hagyott');

        // Az elutasított kérés nem foglal azonosítót, másik helyre küldhető.
        Browser::data($write($b, $url, $receipt('DEMO-200', 2, ['location' => 'R2']), $id));
        Browser::data($write($b, $url, $receipt('DEMO-100', 2, ['status' => 'DAMAGED'])));
        Assert::same([[3, 0], [2, 0]], [$w->stock($items[0], 'R'), $w->stock($items[0], 'R', 'DAMAGED')]);
        $w->do('warehouse_worker', 'putAway', 'R2', 'DEMO-200', 2, 'N');
        Browser::data($write($b, $url, $receipt('DEMO-100', 1, ['location' => 'R2', 'surplus_confirmed' => true])));
    });

    $suite->integration('AC-134 Befejezés: az eltérések előre láthatók, az eredmény tulajdonosonként', static function (World $w) use ($login, $write, $receipt, $extraPackage, $sharedNotice): void {
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $item = $w->item($t1, 'P-1');
        $w->location('R', 'RECEIVING');
        $package = $w->package($t1, [[$item, 5]]);
        $empty = $extraPackage($w, $package, 'K-URES', [[$item, 1]]);
        $missing = $extraPackage($w, $package, 'K-HIANY', [[$item, 7]]);
        [$foreignNotice, $foreign] = $sharedNotice($w, $package, $t2, 'K-T2');
        [$shipment, $notice] = [$w->shipmentOf($package), $w->noticeOf($package)];
        $b = $login($w, 'warehouse_worker');
        Browser::data($write($b, "/api/shipments/{$shipment}/arrivals", ['package_number' => 'K-URES']));
        Browser::data($write($b, "/api/packages/{$package}/receipts", $receipt('P-1', 4)));
        $goods = Browser::data($write($b, "/api/notices/{$notice}/unknown-goods", ['description' => 'Ismeretlen doboz', 'quantity' => 2]))['unknown_goods_id'];

        $shown = Browser::data($b->get("/api/shipments/{$shipment}/differences"));
        Assert::same([$missing, $foreign], array_column($shown['missing_packages'], 'id'));
        Assert::same([$empty], array_column($shown['packages_without_stock'], 'id'));
        Assert::same([[$package, 5, 4], [$empty, 1, 0]], array_map(
            static fn (array $l): array => [$l['package_id'], $l['expected_quantity'], $l['received_quantity']],
            $shown['lines'],
        ));
        Assert::same([$goods], array_column($shown['unknown_goods'], 'id'));

        $id = Call::newRequestId()->value;
        $result = Browser::data($write($b, "/api/shipments/{$shipment}/finish", [], $id));
        Assert::same([['id' => $notice, 'status' => 'DISCREPANCY'], ['id' => $foreignNotice, 'status' => 'DISCREPANCY']], $result['notices']);
        Assert::same($result, Browser::data($write($b, "/api/shipments/{$shipment}/finish", [], $id)), 'Ismételt kérés');
        // Más már befejezte.
        Browser::error($write($b, "/api/shipments/{$shipment}/finish"), 409, 'NOTICE_STATUS_NOT_ALLOWED');
        Browser::error($write($b, "/api/packages/{$package}/receipts", $receipt('P-1', 1)), 409, 'NOTICE_STATUS_NOT_ALLOWED');
        Browser::error($write($b, "/api/notices/{$notice}/unknown-goods", ['description' => 'Doboz', 'quantity' => 1]), 409, 'NOTICE_STATUS_NOT_ALLOWED');

        // Egyezésnél lezárul, és nincs mit mutatni.
        $matching = $w->package($t1, [[$item, 2]]);
        Browser::data($write($b, "/api/packages/{$matching}/receipts", $receipt('P-1', 2)));
        Assert::same(['missing_packages' => [], 'packages_without_stock' => [], 'lines' => [], 'unknown_goods' => []], Browser::data($b->get("/api/shipments/{$w->shipmentOf($matching)}/differences")));
        Assert::same('CLOSED', Browser::data($write($b, "/api/shipments/{$w->shipmentOf($matching)}/finish"))['notices'][0]['status']);
    });

    $suite->integration('AC-127, AC-131 Kolli és tétel felvétele a jogosultnak, utána könyvelhető', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $w->location('R', 'RECEIVING');
        $w->location('R2', 'RECEIVING');
        foreach (['P-1', 'P-2', 'P-3'] as $number) {
            $items[] = $w->item($owner, $number);
        }
        $package = $w->package($owner, [[$items[0], 5]]);
        [$shipment, $notice] = [$w->shipmentOf($package), $w->noticeOf($package)];
        [$worker, $b] = [$login($w, 'warehouse_worker'), $login($w, 'trouble_shooter')];
        [$packages, $lines] = ["/api/notices/{$notice}/packages", "/api/packages/{$package}/lines"];
        $before = $w->snapshot();
        Browser::error($write($worker, $packages, ['package_number' => 'K-UJ', 'item_codes' => ['P-2']]), 403, 'FORBIDDEN');
        Browser::error($write($worker, $lines, ['item_code' => 'P-2']), 403, 'FORBIDDEN');
        Browser::error($write($b, $packages, ['package_number' => 'K-1', 'item_codes' => ['P-2']]), 409, 'PACKAGE_EXISTS');
        Browser::error($write($b, $packages, ['package_number' => 'K-UJ', 'item_codes' => ['P-9']]), 404, 'ITEM_NOT_FOUND');
        Assert::same('item_codes', Browser::error($write($b, $packages, ['package_number' => 'K-UJ']), 422, 'INVALID_INPUT')['details']['field']);
        Browser::error($write($b, $lines, ['item_code' => 'P-1']), 409, 'ITEM_ON_PACKAGE');
        Browser::error($write($b, $lines, ['item_code' => 'P-9']), 404, 'ITEM_NOT_FOUND');
        $w->assertUnchanged($before, 'Az elutasított felvétel változást hagyott');

        $id = Call::newRequestId()->value;
        $line = Browser::data($write($b, $lines, ['item_code' => 'P-2'], $id));
        Assert::same($line, Browser::data($write($b, $lines, ['item_code' => 'P-2'], $id)), 'Ismételt kérés');
        $shown = Browser::data($worker->get("/api/packages/{$package}/item?code=P-2"));
        Assert::same(['UNADVISED', 0, 1], [$shown['origin'], $shown['expected_quantity'], $shown['line_count']]);
        Browser::data($write($worker, "/api/packages/{$package}/receipts", $receipt('P-2', 3)));

        [$new] = Browser::data($write($b, $packages, ['package_number' => 'K-UJ', 'item_codes' => ['P-3'], 'invoice_number' => 'SZLA-1']))['package_ids'];
        $shown = Browser::data($worker->get("/api/packages/{$new}"));
        Assert::same(['UNADVISED', 'EXPECTED', 'SZLA-1', null], [$shown['origin'], $shown['status'], $shown['invoice_number'], $shown['package_type']]);
        Browser::data($write($worker, "/api/shipments/{$shipment}/arrivals", ['package_number' => 'K-UJ']));
        Browser::data($write($worker, "/api/packages/{$new}/receipts", $receipt('P-3', 1, ['location' => 'R2'])));
    });

    $suite->integration('Ismeretlen áru: elhagyható kolli, hibás adat elutasítva, készlethatás nélkül', static function (World $w) use ($login, $write): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        [$package, $other] = [$w->package($owner, [[$item, 1]]), $w->package($owner, [[$item, 1]])];
        $b = $login($w, 'warehouse_worker');
        $url = "/api/notices/{$w->noticeOf($package)}/unknown-goods";
        $valid = ['description' => 'Kék doboz', 'quantity' => 2];
        $before = $w->snapshot();
        foreach ([['description' => ''], ['description' => str_repeat('x', 501)], ['quantity' => 0], ['quantity' => '2'], ['package_id' => 'x']] as $changes) {
            Browser::error($write($b, $url, $changes + $valid), 422, 'INVALID_INPUT');
        }
        // A kolli másik avizóé.
        Browser::error($write($b, $url, ['package_id' => $other] + $valid), 404, 'PACKAGE_NOT_FOUND');
        $w->assertUnchanged($before, 'Az elutasított jelzés változást hagyott');
        Assert::same([], Browser::data($write($b, $url, $valid))['package_ids']);
        Assert::same([$package], Browser::data($write($b, $url, ['package_id' => $package, 'description' => str_repeat('x', 500)] + $valid))['package_ids']);
        Assert::same([2, 0], [$w->count('inbound_unknown_goods'), $w->count('stock_movements')]);
    });

    // ---------------------------------------------------------------- Hozzáférés

    $suite->integration('A request_id nélküli vagy hibás azonosítójú írás 422, változás nélkül', static function (World $w) use ($login, $receipt, $routes): void {
        $owner = $w->owner('T1');
        $w->location('R', 'RECEIVING');
        $w->item($owner, 'P-2');
        $package = $w->package($owner, [[$w->item($owner, 'P-1'), 5]]);
        $ids = ['shipments' => $w->shipmentOf($package), 'packages' => $package, 'notices' => $w->noticeOf($package)];
        // Az azonosítón kívül minden mező helyes, így csak az lehet az elutasítás oka.
        $body = $receipt('P-1', 1) + ['package_number' => 'K-UJ', 'item_codes' => ['P-2'], 'description' => 'Doboz'];
        $b = $login($w, 'trouble_shooter');
        $before = $w->snapshot();
        $checked = 0;
        foreach ($routes($w) as $route) {
            if ($route->method === 'GET') {
                continue;
            }
            $url = str_replace('{id}', (string) $ids[explode('/', $route->pattern)[2]], $route->pattern);
            foreach ([[], ['request_id' => null], ['request_id' => 5], ['request_id' => 'nem-uuid']] as $id) {
                $error = Browser::error($b->post($url, $id + $body), 422, 'INVALID_INPUT');
                Assert::same('request_id', $error['details']['field'], $route->pattern);
            }
            $checked++;
        }
        Assert::same(7, $checked, 'Írások száma');
        foreach (['surplus_confirmed' => null, 'quantity' => '1', 'location' => null, 'item_code' => 5] as $field => $value) {
            $error = Browser::error($b->post("/api/packages/{$package}/receipts", [$field => $value, 'request_id' => Call::newRequestId()->value] + $body), 422, 'INVALID_INPUT');
            Assert::same($field, $error['details']['field']);
        }
        $w->assertUnchanged($before, 'Az elutasított kérés változást hagyott');
    });

    $suite->integration('AC-117 Az átvétel végpontjai a szükséges jog nélkül 403, változás nélkül', static function (World $w) use ($login, $receipt, $routes): void {
        $owner = $w->owner('T1');
        $w->location('R', 'RECEIVING');
        $w->item($owner, 'P-2');
        $package = $w->package($owner, [[$w->item($owner, 'P-1'), 5]]);
        $ids = ['shipments' => $w->shipmentOf($package), 'packages' => $package, 'notices' => $w->noticeOf($package)];
        $body = $receipt('P-1', 1) + ['package_number' => 'K-UJ', 'item_codes' => ['P-2'], 'description' => 'Doboz'];
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $actor = $w->actorOf($role, $owner);
            $b = $login($w, $role, $owner);
            $refused = 0;
            $before = $w->snapshot();
            foreach ($routes($w) as $route) {
                $needed = preg_match('~/(lines|packages)\z~', $route->pattern) === 1 ? Permission::InboundAuthorize : Permission::ReceiptConfirm;
                Assert::same([$needed], $route->access->permissions, $route->pattern);
                if ($actor->can($needed)) {
                    continue;
                }
                $url = str_replace('{id}', (string) $ids[explode('/', $route->pattern)[2]], $route->pattern);
                Browser::error($b->send($route->method, $url, ['request_id' => Call::newRequestId()->value] + $body), 403, 'FORBIDDEN');
                $refused++;
            }
            $w->assertUnchanged($before, "{$role}: a tiltott kérés változást hagyott");
            Assert::same(match ($role) {
                'trouble_shooter', 'warehouse_manager' => 0,
                'warehouse_worker', 'admin' => 2,
                default => 13,
            }, $refused, "{$role}: elutasított végpontok");
        }
    });

    $suite->integration('AC-117 Idegen és nem létező szállítmány, kolli, avizó azonos 404; közösből csak a saját rész látszik', static function (World $w) use ($login, $write, $receipt, $sharedNotice, $withLimitedReceiver, $routes): void {
        $withLimitedReceiver($w, static function () use ($w, $login, $write, $receipt, $sharedNotice, $routes): void {
            [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
            $w->location('R', 'RECEIVING');
            $item = $w->item($t1, 'P-1');
            $w->item($t1, 'P-2');
            $foreign = $w->package($t1, [[$item, 5]]);
            $shared = $w->package($t1, [[$item, 5]]);
            [$ownNotice, $own] = $sharedNotice($w, $shared, $t2, 'K-T2');
            $b = $login($w, 'owner_user', $t2);
            $body = $receipt('P-1', 1) + ['package_number' => 'K-1', 'item_codes' => ['P-2'], 'description' => 'Doboz'];
            $before = $w->snapshot();
            $code = ['shipments' => 'SHIPMENT_NOT_FOUND', 'packages' => 'PACKAGE_NOT_FOUND', 'notices' => 'NOTICE_NOT_FOUND'];
            $ids = ['shipments' => $w->shipmentOf($foreign), 'packages' => $foreign, 'notices' => $w->noticeOf($foreign)];
            foreach ($routes($w) as $route) {
                if (!str_contains($route->pattern, '{id}')) {
                    continue;
                }
                $kind = explode('/', $route->pattern)[2];
                $answers = array_map(static fn (int $id): array => Browser::error($b->send(
                    $route->method,
                    str_replace('{id}', (string) $id, $route->pattern) . ($route->method === 'GET' ? '?code=P-1' : ''),
                    ['request_id' => Call::newRequestId()->value] + $body,
                ), 404, $code[$kind]), [$ids[$kind], 999_999_999]);
                Assert::same($answers[1], $answers[0], "{$route->method} {$route->pattern}");
            }
            // A közös szállítmány idegen kollija és avizója sem érhető el, és a teljes szállítmány nem fejezhető be.
            $shipment = $w->shipmentOf($shared);
            Browser::error($b->get("/api/packages/{$shared}"), 404, 'PACKAGE_NOT_FOUND');
            Browser::error($write($b, "/api/shipments/{$shipment}/arrivals", ['package_number' => 'K-2']), 404, 'PACKAGE_NOT_FOUND');
            Browser::error($write($b, "/api/shipments/{$shipment}/finish"), 404, 'SHIPMENT_NOT_FOUND');
            $w->assertUnchanged($before, 'Az elutasított kérés változást hagyott');

            $list = Browser::data($b->get('/api/shipments'));
            Assert::same([1, [$shipment]], [$list['total'], array_column($list['shipments'], 'id')]);
            Assert::same(0, Browser::data($b->get('/api/shipments?q=SZ-1'))['total'], 'Idegen szállítmány a keresésben sem számít.');
            $shown = Browser::data($b->get("/api/shipments/{$shipment}"));
            Assert::same([[$ownNotice], [$own]], [array_column($shown['notices'], 'id'), array_column($shown['packages'], 'id')]);
            $differences = $b->get("/api/shipments/{$shipment}/differences");
            Assert::same([$own], array_column(Browser::data($differences)['missing_packages'], 'id'));
            foreach ([json_encode([$list, $shown]), $differences->body] as $text) {
                foreach (['"T1"', 'T1 Kital', 'K-2', 'P-1'] as $hidden) {
                    Assert::notContains($hidden, $text);
                }
            }
            $result = Browser::data($write($b, "/api/shipments/{$shipment}/arrivals", ['package_number' => 'K-T2']));
            Assert::same([['id' => $ownNotice, 'status' => 'RECEIVING']], $result['notices']);
        });
    });

    $suite->integration('A sorrend és a szűrés idegen avizó állapotát nem árulja el', static function (World $w) use ($login, $sharedNotice, $withLimitedReceiver): void {
        $withLimitedReceiver($w, static function () use ($w, $login, $sharedNotice): void {
            [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
            $item = $w->item($t1, 'P-1');
            [$older, $newer] = [$w->package($t1, [[$item, 1]]), $w->package($t1, [[$item, 1]])];
            foreach ([$older, $newer] as $package) {
                [$notice] = $sharedNotice($w, $package, $t2, 'K-T2');
                $w->sql("UPDATE inbound_notices SET status = 'DISCREPANCY' WHERE id = ?", [$notice]);
            }
            $w->sql("UPDATE inbound_notices SET status = 'DISCREPANCY' WHERE id = ?", [$w->noticeOf($newer)]);
            $numbers = static fn (Browser $b, string $query = ''): array => array_column(Browser::data($b->get("/api/shipments{$query}"))['shipments'], 'shipment_number');
            Assert::same(['SZ-1', 'SZ-2'], $numbers($login($w, 'warehouse_worker')), 'A mindent látónál a folyamatban lévő áll elöl.');
            $limited = $login($w, 'owner_user', $t2);
            Assert::same(['SZ-2', 'SZ-1'], $numbers($limited));
            Assert::same([], $numbers($limited, '?status=RECEIVING'));
        });
    });

    $suite->integration('A lekérdezések száma nem nő a sorok számával', static function (World $w) use ($login, $extraPackage): void {
        $owner = $w->owner('T1');
        $w->location('R', 'RECEIVING');
        $item = $w->item($owner, 'P-1');
        $package = $w->package($owner, [[$item, 5]]);
        $w->do('warehouse_worker', 'receive', $package, 'P-1', 'R', 1);
        $shipment = $w->shipmentOf($package);
        $b = $login($w, 'warehouse_worker');
        $urls = [
            '/api/shipments', "/api/shipments/{$shipment}", "/api/shipments/{$shipment}/differences", "/api/packages/{$package}",
            "/api/packages/{$package}/item?code=P-1", "/api/packages/{$package}/receipts",
        ];
        $measure = static function () use ($w, $b, $urls): array {
            foreach ($urls as $url) {
                $count = 0;
                $w->environment->hook->after = static function () use (&$count): void {
                    $count++;
                };
                Browser::data($b->get($url));
                $w->environment->hook->after = null;
                $counts[$url] = $count;
            }

            return $counts;
        };
        $few = $measure();
        for ($i = 0; $i < 12; $i++) {
            $w->package($owner, [[$item, 1]], false);
            $w->location("R-{$i}", 'RECEIVING');
            $extraPackage($w, $package, "K-X{$i}", [[$item, 2], [$item, 3]]);
            $w->sql("INSERT INTO inbound_lines (package_id, owner_id, item_id, origin, purchase_order_number, purchase_order_line, expected_quantity)
                VALUES (?, ?, ?, 'ADVISED', '4500000003', ?, 1)", [$package, $owner, $w->item($owner, "P-X{$i}"), (string) $i]);
            $i % 2 === 0 && $w->do('warehouse_worker', 'arrivePackage', $shipment, "K-X{$i}");
            $w->do('warehouse_worker', 'receive', $package, "P-X{$i}", "R-{$i}", 1);
        }
        Assert::same($few, $measure());
        Assert::true(max($few) <= 12, 'Túl sok lekérdezés: ' . json_encode($few));
    });
};
