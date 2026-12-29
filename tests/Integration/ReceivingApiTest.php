<?php

declare(strict_types=1);

use App\Core\Response;
use App\Core\Route;
use App\Domain\Stock\StockStatus;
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
        'item_code' => $code, 'location' => 'N', 'quantity' => $quantity, 'status' => 'AVAILABLE', 'surplus_confirmed' => false,
    ];
    /** Kolli lerakása a tesztek átvételi zónájába. */
    $arrival = static fn (string $number, string $zone = 'ZONA'): array => ['package_number' => $number, 'zone' => $zone];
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
    /** Az átvétel végpontjai; a jogosult irodai műveleteit az OfficeInboundTest vizsgálja. @return list<Route> */
    $routes = static fn (World $w): array => array_values(array_filter(
        $w->web()->http->router->routes(),
        static fn (Route $r): bool => preg_match('~\A/api/(shipments|packages|notices)~', $r->pattern) === 1
            && $r->access->permissions !== [Permission::InboundResolve],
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

    $suite->integration('AC-125, AC-135 Minden válasz a leírt mezőket adja, tételérték és pénznem nélkül, ISO időponttal, értékolvasó joggal is', static function (World $w) use ($login, $write, $arrival, $receipt, $extraPackage, $routes): void {
        $w->zone();
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $other = $w->item($owner, 'P-2');
        $w->item($owner, 'P-3');
        $w->location('N', 'NEW_PART');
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
        $call($b, 'POST', '/api/shipments/{id}/arrivals', $shipment, $arrival('K-1'));
        $call($b, 'POST', '/api/packages/{id}/undo-arrival', $package);
        $call($b, 'POST', '/api/shipments/{id}/arrivals', $shipment, $arrival('K-1'));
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
        $waiting = $call($b, 'GET', '/api/packages', 0, query: '?status=ARRIVED');
        $pending = Browser::data($b->get('/api/inbound/pending-items'));
        $call($b, 'POST', '/api/packages/{id}/done', $package);
        $call($b, 'POST', '/api/packages/{id}/reopen', $package);
        $call($b, 'POST', '/api/packages/{id}/done', $package);
        $done = Browser::data($b->get("/api/packages/{$package}"));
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
        $packageKeys = ['id', 'notice_id', 'owner_id', 'owner_name', 'package_number', 'package_type', 'origin', 'status', 'zone', 'arrived_at', 'done_at', 'done_by', 'line_count', 'received_line_count', 'has_receipts', 'has_open_no_fit'];
        $itemKeys = ['item_id', 'item_number', 'item_name', 'item_status', 'origin', 'line_count', 'expected_quantity', 'received_quantity', 'damaged_quantity', 'on_hold_quantity'];
        $lineKeys = ['id', 'notice_id', 'package_id', 'package_number', 'item_number', 'item_name', 'origin', 'expected_quantity', 'received_quantity', 'damaged_quantity', 'on_hold_quantity'];
        Assert::same(['shipments', 'page', 'size', 'total'], array_keys($list));
        Assert::same($shipmentKeys, array_keys($list['shipments'][0]));
        Assert::same(['id', 'owner_id', 'owner_code', 'owner_name', 'status', 'package_count', 'arrived_count', 'done_count'], array_keys($list['shipments'][0]['notices'][0]));
        Assert::same([...$shipmentKeys, 'packages'], array_keys($detail));
        Assert::same($packageKeys, array_keys($detail['packages'][0]));
        Assert::same([...$packageKeys, 'shipment_id', 'shipment_number', 'notice_status', 'invoice_number', 'items'], array_keys($one));
        Assert::same([...$itemKeys, 'on_hold', 'standard_location', 'no_fit_report', 'obstacle'], array_keys($one['items'][0]));
        Assert::same([...$itemKeys, 'on_hold', 'can_report_no_fit', 'targets'], array_keys($scanned));
        Assert::same(array_slice($one['items'][0], 0, 11), array_slice($scanned, 0, 11), 'A beolvasott cikk ugyanaz az elem.');
        Assert::same(['AVAILABLE', 'DAMAGED'], array_keys($scanned['targets']));
        Assert::same(['target_type' => 'NEW_PART', 'target' => null, 'locations' => ['N'], 'obstacle' => null], $scanned['targets']['AVAILABLE']);
        Assert::same(['packages', 'page', 'size', 'total'], array_keys($waiting));
        Assert::same([...$packageKeys, 'shipment_id', 'shipment_number', 'notice_status'], array_keys($waiting['packages'][0]));
        Assert::same(['items', 'page', 'size', 'total'], array_keys($pending));
        $keys = array_keys($pending['items'][0]);
        sort($keys);
        Assert::same(['item_id', 'item_name', 'item_number', 'item_status', 'owner_code', 'owner_id', 'owner_name', 'package_count', 'pending_quantity'], $keys);
        Assert::same(['missing_packages', 'packages_not_done', 'packages_without_stock', 'lines', 'unknown_goods'], array_keys($differences));
        Assert::same($packageKeys, array_keys($differences['missing_packages'][0]));
        Assert::same([$package], array_column($differences['packages_not_done'], 'id'));
        Assert::same($lineKeys, array_keys($differences['lines'][0]));
        Assert::same(['id', 'notice_id', 'package_id', 'description', 'quantity', 'reported_at'], array_keys($differences['unknown_goods'][0]));
        Assert::same(
            ['id', 'item_id', 'item_number', 'quantity', 'status', 'stock_status', 'location', 'received_by', 'received_at', 'corrected_at', 'correction_reason', 'reported_quantity', 'replacement_receipt_id'],
            array_keys($receipts['receipts'][0]),
        );
        Assert::same(['shipment_id', 'notices', 'package_ids', 'line_id', 'unknown_goods_id'], array_keys($added));

        // A mezők értéke a rögzített adat.
        Assert::same(['T1 Kitalált Kft.', 'RECEIVING', 'SZ-1', 'SZLA-1', $shipment], [$one['owner_name'], $one['notice_status'], $one['shipment_number'], $one['invoice_number'], $one['shipment_id']]);
        Assert::same([$booked['receipt_id'], 'u.admin neve', 'N'], [$receipts['receipts'][0]['id'], $receipts['receipts'][0]['received_by'], $receipts['receipts'][0]['location']]);
        Assert::same(['ZONA', 'ARRIVED', null, null], [$one['zone'], $one['status'], $one['done_at'], $one['done_by']]);
        Assert::same(['DONE', 'u.admin neve', true], [$done['status'], $done['done_by'], $done['done_at'] !== null]);
        Assert::same([[$notice, 'RECEIVING']], array_map(static fn (array $n): array => [$n['id'], $n['status']], $goods['notices']));
        Assert::same([$missing, $added['package_ids'][0]], array_column($differences['missing_packages'], 'id'));
        Assert::true(in_array($line['line_id'], array_column($differences['lines'], 'id'), true), 'A felvett tétel eltérés.');
    });

    $suite->integration('H4 A has_receipts pontosan a visszavonás feltétele, javított és leltárra váró átvételnél is', static function (World $w) use ($login, $write): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 1);
        $received = static function () use ($w, $owner, $item): array {
            $package = $w->package($owner, [[$item, 5]]);

            return [$package, $w->do('warehouse_worker', 'receive', $package, 'P-1', 'A', 5)->receiptId];
        };
        $cases = ['könyvelés nélkül' => [$w->package($owner, [[$item, 5]]), false]];
        [$package] = $received();
        $cases['könyvelve'] = [$package, true];
        [$package, $id] = $received();
        $w->do('trouble_shooter', 'correctReceipt', $id, 0, 'Tévedés');
        $cases['nullára javítva'] = [$package, false];
        [$package, $id] = $received();
        // Minden darab lefoglalt, ezért a javítás leltárra vár.
        $w->run($w->reserveCall($owner, $item, 11));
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
        $w->location('N', 'NEW_PART');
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
        $w->location('N2', 'NEW_PART');
        $w->location('N3', 'NEW_PART');
        // A 222 a P-B vonalkódja és egy a kolliban nem szereplő cikk száma: a kolli cikke a nyertes.
        foreach (['P-A' => $a, 'p-a' => $a, '111' => $a, ' 111 ' => $a, '222' => $b1] as $code => $item) {
            $code = (string) $code;
            Assert::same($item, Browser::data($scan($code))['item_id'], $code);
            Assert::same($item, Browser::data($write($b, "/api/packages/{$package}/receipts", $receipt($code, 1, ['location' => $item === $a ? 'N' : 'N2'])))['item_id'], $code);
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
            $booking = Browser::error($write($b, "/api/packages/{$package}/receipts", $receipt((string) $code, 1, ['location' => 'N3'])), 409, $error);
            Assert::same($details, $read['details'] ?? null, (string) $code);
            Assert::same([$booking['message'], $booking['details']['known_item'] ?? null], [$read['message'], $read['details']['known_item'] ?? null], (string) $code);
        }
        Assert::same('code', Browser::error($b->get("/api/packages/{$package}/item"), 422, 'INVALID_INPUT')['details']['field']);
        Browser::error($scan(str_repeat('9', 65)), 422, 'INVALID_INPUT');
        $w->assertUnchanged($before, 'Az elutasított beolvasás változást hagyott');
    });

    $suite->integration('AC-133 Más által megkezdett kolli: 8/12 haladás, a korábbi könyvelésekkel, folytatható', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $w->location('N', 'NEW_PART');
        for ($i = 1; $i <= 12; $i++) {
            $lines[] = [$w->item($owner, "P-{$i}"), 2];
            $w->location("N-{$i}", 'NEW_PART');
        }
        $package = $w->package($owner, $lines);
        $first = $login($w, 'warehouse_worker');
        for ($i = 1; $i <= 8; $i++) {
            Browser::data($write($first, "/api/packages/{$package}/receipts", $receipt("P-{$i}", 2, ['location' => "N-{$i}"])));
        }
        // A részben átvett tétel még nem kész.
        Browser::data($write($first, "/api/packages/{$package}/receipts", $receipt('P-9', 1, ['location' => 'N-9'])));
        $second = $login($w, 'warehouse_manager');
        $shown = Browser::data($second->get("/api/packages/{$package}"));
        Assert::same([12, 8, 12], [$shown['line_count'], $shown['received_line_count'], count($shown['items'])]);
        $receipts = Browser::data($second->get("/api/packages/{$package}/receipts"))['receipts'];
        Assert::same([9, ['u.warehouse_worker neve']], [count($receipts), array_values(array_unique(array_column($receipts, 'received_by')))]);
        Browser::data($write($second, "/api/packages/{$package}/receipts", $receipt('P-9', 1, ['location' => 'N-9'])));
        Assert::same(9, Browser::data($first->get("/api/packages/{$package}"))['received_line_count']);
    });

    // ---------------------------------------------------------------- Írás

    $suite->integration('AC-126, AC-127 A kolli egyszer válik átvetté; másik szállítmány kollija nem', static function (World $w) use ($login, $write, $arrival): void {
        $w->zone();
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        [$package, $other] = [$w->package($owner, [[$item, 1]], false), $w->package($owner, [[$item, 1]], false)];
        $shipment = $w->shipmentOf($package);
        $b = $login($w, 'warehouse_worker');
        $url = "/api/shipments/{$shipment}/arrivals";
        $id = Call::newRequestId()->value;
        $result = Browser::data($write($b, $url, $arrival('K-1'), $id));
        Assert::same(
            ['shipment_id' => $shipment, 'notices' => [['id' => $w->noticeOf($package), 'status' => 'RECEIVING']], 'package_ids' => [$package], 'line_id' => null, 'unknown_goods_id' => null],
            $result,
        );
        $before = $w->snapshot();
        Assert::same($result, Browser::data($write($b, $url, $arrival('K-1'), $id)), 'Ismételt kérés');
        Assert::same(['package_id' => $package], Browser::error($write($b, $url, $arrival('K-1')), 409, 'PACKAGE_ALREADY_ARRIVED')['details']);
        foreach (['K-2', 'k-1', 'K-NINCS'] as $number) {
            Browser::error($write($b, $url, $arrival($number)), 404, 'PACKAGE_NOT_FOUND');
        }
        $w->assertUnchanged($before, 'Az elutasított beolvasás változást hagyott');
        Assert::same(['EXPECTED'], $w->column('SELECT status FROM inbound_packages WHERE id = ?', [$other]));

        $w->do('warehouse_manager', 'cancelShipment', $w->shipmentOf($other), 'Téves');
        Browser::error($write($b, "/api/shipments/{$w->shipmentOf($other)}/arrivals", $arrival('K-2')), 409, 'NOTICE_STATUS_NOT_ALLOWED');
    });

    $suite->integration('AC-128 Az egyetlen átvett kolli visszavonása után a szállítmány újra várt; könyvelés után elutasított', static function (World $w) use ($login, $write, $arrival, $receipt): void {
        $w->zone();
        $owner = $w->owner('T1');
        $w->location('N', 'NEW_PART');
        $package = $w->package($owner, [[$w->item($owner, 'P-1'), 5]], false);
        $shipment = $w->shipmentOf($package);
        $b = $login($w, 'warehouse_worker');
        $arrive = static fn (): array => Browser::data($write($b, "/api/shipments/{$shipment}/arrivals", $arrival('K-1')));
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
        $w->location('N', 'NEW_PART');
        $package = $w->package($owner, [[$item, 60], [$item, 40]]);
        $b = $login($w, 'warehouse_worker');
        $url = "/api/packages/{$package}/receipts";
        $id = Call::newRequestId()->value;
        $first = Browser::data($write($b, $url, $receipt('P-1', 90), $id));
        Assert::same($first, Browser::data($write($b, $url, $receipt('P-1', 90), $id)), 'Az ismétlés az eredeti választ adja.');
        Assert::same([1, [90, 0]], [$w->count('stock_operations', "movement_type = 'RECEIPT'"), $w->stock($item, 'N')]);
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
        Assert::same([2, [105, 0]], [$w->count('stock_operations', "movement_type = 'RECEIPT'"), $w->stock($item, 'N')]);
        Assert::same([105], array_map(intval(...), $w->column('SELECT SUM(quantity) FROM stock_movements WHERE item_id = ?', [$item])), 'A készlet a mozgások összege');
        Assert::same(105, Browser::data($b->get("/api/packages/{$package}/item?code=P-1"))['received_quantity']);
    });

    $suite->integration('AC-132 Sérült és visszatartott áru csak zárolt helyre kerül; a válasz a tényleges állapotot adja', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $items = [$w->item($owner, 'P-1'), $w->item($owner, 'P-2')];
        $w->location('N', 'NEW_PART');
        $w->location('Z', 'BLOCKED');
        $w->location('Z2', 'BLOCKED');
        $w->location('A');
        $package = $w->package($owner, [[$items[0], 5], [$items[1], 5]]);
        $w->setItemStatus($items[1], 'DISCONTINUED');
        $b = $login($w, 'warehouse_worker');
        $url = "/api/packages/{$package}/receipts";
        $scan = static fn (string $code): array => Browser::data($b->get("/api/packages/{$package}/item?code={$code}"));
        [$damaged, $held] = [$scan('P-1'), $scan('P-2')];
        Assert::same([false, 'NEW_PART', 'BLOCKED'], [$damaged['on_hold'], ...array_column($damaged['targets'], 'target_type')]);
        Assert::same([true, false, 'BLOCKED', 'BLOCKED'], [$held['on_hold'], $held['can_report_no_fit'], ...array_column($held['targets'], 'target_type')]);
        Assert::same(['Z', 'Z2'], $held['targets']['AVAILABLE']['locations']);
        Assert::same('DAMAGED', Browser::data($write($b, $url, $receipt('P-1', 2, ['status' => 'DAMAGED', 'location' => 'Z'])))['stock_status']);
        Assert::same('ON_HOLD', Browser::data($write($b, $url, $receipt('P-2', 3, ['location' => 'Z2'])))['stock_status']);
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
        // Sérült és visszatartandó áru csak zárolt helyre, ép oda nem; átvételi zónába semmi.
        foreach ([
            ['P-1', 'AVAILABLE', 'A'], ['P-1', 'AVAILABLE', 'Z'], ['P-1', 'AVAILABLE', 'ZONA'], ['P-1', 'DAMAGED', 'N'],
            ['P-1', 'DAMAGED', 'ZONA'], ['P-2', 'AVAILABLE', 'N'], ['P-2', 'AVAILABLE', 'ZONA'],
        ] as [$code, $status, $location]) {
            Browser::error($write($b, $url, $receipt($code, 1, ['status' => $status, 'location' => $location])), 409, 'LOCATION_WRONG_TYPE');
        }
        $w->assertUnchanged($before, 'Az elutasított készletre vétel változást hagyott');
    });

    $suite->integration('AC-155, AC-156 Más cikk helyére nem vehető át áru, a kiürült hely újra használható', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $items = [$w->item($owner, 'DEMO-100'), $w->item($owner, 'DEMO-200')];
        $w->location('N', 'NEW_PART');
        $w->location('N2', 'NEW_PART');
        $w->location('A');
        $w->location('Z', 'BLOCKED');
        $package = $w->package($owner, [[$items[0], 5], [$items[1], 5]]);
        $b = $login($w, 'warehouse_worker');
        $url = "/api/packages/{$package}/receipts";
        Browser::data($write($b, $url, $receipt('DEMO-100', 3)));
        $before = $w->snapshot();
        $id = Call::newRequestId()->value;
        $error = Browser::error($write($b, $url, $receipt('DEMO-200', 5), $id), 409, 'LOCATION_HAS_OTHER_ITEM');
        Assert::same('A(z) N helyen már más cikk áll: DEMO-100. Válasszon másik helyet.', $error['message']);
        Assert::same(['location' => 'N', 'item_number' => 'DEMO-100'], $error['details']);
        $w->assertUnchanged($before, 'Az elutasított készletre vétel változást hagyott');

        // Az elutasított kérés nem foglal azonosítót, másik helyre küldhető.
        Browser::data($write($b, $url, $receipt('DEMO-200', 2, ['location' => 'N2']), $id));
        Browser::data($write($b, $url, $receipt('DEMO-100', 2, ['status' => 'DAMAGED', 'location' => 'Z'])));
        Assert::same([[3, 0], [2, 0]], [$w->stock($items[0], 'N'), $w->stock($items[0], 'Z', 'DAMAGED')]);
        // A zárolt helyre ugyanez a szabály.
        $error = Browser::error($write($b, $url, $receipt('DEMO-200', 1, ['status' => 'DAMAGED', 'location' => 'Z'])), 409, 'LOCATION_HAS_OTHER_ITEM');
        Assert::same(['location' => 'Z', 'item_number' => 'DEMO-100'], $error['details']);
        $w->run($w->assignCall('N2', 'DEMO-200', 'A'));
        Browser::data($write($b, $url, $receipt('DEMO-100', 1, ['location' => 'N2', 'surplus_confirmed' => true])));
    });

    $suite->integration('AC-134, AC-162 Befejezés: az eltérések előre láthatók, az eredmény tulajdonosonként', static function (World $w) use ($login, $write, $arrival, $receipt, $extraPackage, $sharedNotice): void {
        $w->zone();
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $item = $w->item($t1, 'P-1');
        $w->location('N', 'NEW_PART');
        $package = $w->package($t1, [[$item, 5]]);
        $empty = $extraPackage($w, $package, 'K-URES', [[$item, 1]]);
        $missing = $extraPackage($w, $package, 'K-HIANY', [[$item, 7]]);
        [$foreignNotice, $foreign] = $sharedNotice($w, $package, $t2, 'K-T2');
        [$shipment, $notice] = [$w->shipmentOf($package), $w->noticeOf($package)];
        $b = $login($w, 'warehouse_worker');
        Browser::data($write($b, "/api/shipments/{$shipment}/arrivals", $arrival('K-URES')));
        Browser::data($write($b, "/api/packages/{$package}/receipts", $receipt('P-1', 4)));
        $goods = Browser::data($write($b, "/api/notices/{$notice}/unknown-goods", ['description' => 'Ismeretlen doboz', 'quantity' => 2]))['unknown_goods_id'];

        $shown = Browser::data($b->get("/api/shipments/{$shipment}/differences"));
        Assert::same([$missing, $foreign], array_column($shown['missing_packages'], 'id'));
        Assert::same([[$package, $empty], []], [array_column($shown['packages_not_done'], 'id'), $shown['packages_without_stock']]);
        Assert::same([[$package, 5, 4], [$empty, 1, 0]], array_map(
            static fn (array $l): array => [$l['package_id'], $l['expected_quantity'], $l['received_quantity']],
            $shown['lines'],
        ));
        Assert::same([$goods], array_column($shown['unknown_goods'], 'id'));

        // AC-162: nyitott kollival nem fejezhető be, a válasz megnevezi őket; a várt kolli nem akadály.
        $before = $w->snapshot();
        $error = Browser::error($write($b, "/api/shipments/{$shipment}/finish"), 409, 'PACKAGES_NOT_DONE');
        Assert::same(['packages' => [['id' => $package, 'package_number' => 'K-1'], ['id' => $empty, 'package_number' => 'K-URES']]], $error['details']);
        $w->assertUnchanged($before, 'Az elutasított befejezés változást hagyott');
        foreach ([$package, $empty] as $done) {
            Browser::data($write($b, "/api/packages/{$done}/done"));
        }
        $shown = Browser::data($b->get("/api/shipments/{$shipment}/differences"));
        Assert::same([[$missing, $foreign], [], [$empty], 2], [
            array_column($shown['missing_packages'], 'id'), $shown['packages_not_done'],
            array_column($shown['packages_without_stock'], 'id'), count($shown['lines']),
        ]);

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
        Browser::data($write($b, "/api/packages/{$matching}/done"));
        Assert::same(['missing_packages' => [], 'packages_not_done' => [], 'packages_without_stock' => [], 'lines' => [], 'unknown_goods' => []], Browser::data($b->get("/api/shipments/{$w->shipmentOf($matching)}/differences")));
        Assert::same('CLOSED', Browser::data($write($b, "/api/shipments/{$w->shipmentOf($matching)}/finish"))['notices'][0]['status']);
    });

    $suite->integration('AC-127, AC-131 Kolli és tétel felvétele a jogosultnak, utána könyvelhető', static function (World $w) use ($login, $write, $arrival, $receipt): void {
        $w->zone();
        $owner = $w->owner('T1');
        $w->location('N', 'NEW_PART');
        $w->location('N2', 'NEW_PART');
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
        Browser::data($write($worker, "/api/shipments/{$shipment}/arrivals", $arrival('K-UJ')));
        Browser::data($write($worker, "/api/packages/{$new}/receipts", $receipt('P-3', 1, ['location' => 'N2'])));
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

    $suite->integration('AC-159 Kolli csak aktív átvételi zónába rakható le; elutasításnál várt marad', static function (World $w) use ($login, $write, $arrival): void {
        $owner = $w->owner('T1');
        $package = $w->package($owner, [[$w->item($owner, 'P-1'), 5]], false);
        $w->zone();
        $w->location('N', 'NEW_PART');
        $w->location('A');
        $b = $login($w, 'warehouse_worker');
        $url = "/api/shipments/{$w->shipmentOf($package)}/arrivals";
        $before = $w->snapshot();
        foreach ([['package_number' => 'K-1'], ['package_number' => 'K-1', 'zone' => null], ['package_number' => 'K-1', 'zone' => 5]] as $body) {
            Assert::same('zone', Browser::error($write($b, $url, $body), 422, 'INVALID_INPUT')['details']['field']);
        }
        Browser::error($write($b, $url, $arrival('K-1', 'NINCS')), 404, 'LOCATION_NOT_FOUND');
        foreach (['N', 'A'] as $code) {
            Browser::error($write($b, $url, $arrival('K-1', $code)), 409, 'LOCATION_WRONG_TYPE');
        }
        $w->assertUnchanged($before, 'Az elutasított lerakás változást hagyott');
        foreach (['LOCKED', 'INACTIVE', 'COUNTING'] as $status) {
            $w->setLocationStatus('ZONA', $status);
            Browser::error($write($b, $url, $arrival('K-1')), 409, 'LOCATION_STATUS_NOT_ALLOWED');
        }
        Assert::same('EXPECTED', Browser::data($b->get("/api/packages/{$package}"))['status']);
        $w->setLocationStatus('ZONA', 'ACTIVE');
        Browser::data($write($b, $url, $arrival('K-1')));
        Assert::same(['ARRIVED', 'ZONA', null], [...array_values(array_intersect_key(Browser::data($b->get("/api/packages/{$package}")), ['status' => 1, 'zone' => 1])), $w->ownerOf('ZONA')]);
        Assert::same([0, 0], [$w->count('stock'), $w->count('stock_movements')], 'A lerakás készletet nem hoz létre.');
    });

    $suite->integration('AC-162 Lezárt társavizó átállás előtti, átvett kollija nem akadályozza a visszaadott avizó befejezését', static function (World $w) use ($login, $write, $receipt, $sharedNotice): void {
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $w->location('N', 'NEW_PART');
        $package = $w->package($t1, [[$w->item($t1, 'P-1'), 5]]);
        [$foreignNotice, $foreign] = $sharedNotice($w, $package, $t2, 'K-T2');
        [$shipment, $notice] = [$w->shipmentOf($package), $w->noticeOf($package)];
        $w->arrive($shipment, 'K-T2');
        $b = $login($w, 'warehouse_worker');
        Browser::data($write($b, "/api/packages/{$package}/receipts", $receipt('P-1', 5)));
        $w->finishShipment($shipment);
        Assert::same(['CLOSED', 'DISCREPANCY'], [$w->noticeStatus($notice), $w->noticeStatus($foreignNotice)]);
        // Az átállás előtti adat: a kolli zóna és készre jelentés nélkül, átvett állapotban maradt.
        $w->sql("UPDATE inbound_packages SET status = 'ARRIVED', zone_location_id = NULL, done_by = NULL, done_at = NULL WHERE id = ?", [$package]);
        $w->do('warehouse_manager', 'reopen', $foreignNotice);
        $w->do('warehouse_worker', 'reopenPackage', $foreign);

        $notDone = static fn (): array => array_column(Browser::data($b->get("/api/shipments/{$shipment}/differences"))['packages_not_done'], 'id');
        Assert::same([$foreign], $notDone());
        $error = Browser::error($write($b, "/api/shipments/{$shipment}/finish"), 409, 'PACKAGES_NOT_DONE');
        Assert::same([['id' => $foreign, 'package_number' => 'K-T2']], $error['details']['packages']);
        Browser::data($write($b, "/api/packages/{$foreign}/done"));
        Assert::same([], $notDone());
        $result = Browser::data($write($b, "/api/shipments/{$shipment}/finish"));
        Assert::same([['id' => $foreignNotice, 'status' => 'DISCREPANCY']], $result['notices']);
        Assert::same('CLOSED', $w->noticeStatus($notice));
    });

    $suite->integration('AC-160 Kész kollira csak újranyitás után könyvelhető; minden lépés egyszer', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('N', 'NEW_PART');
        $package = $w->package($owner, [[$item, 10]]);
        $b = $login($w, 'warehouse_worker');
        $url = "/api/packages/{$package}";
        Browser::error($write($b, "{$url}/reopen"), 409, 'PACKAGE_NOT_DONE');
        Browser::data($write($b, "{$url}/receipts", $receipt('P-1', 8)));
        $id = Call::newRequestId()->value;
        $result = Browser::data($write($b, "{$url}/done", [], $id));
        Assert::same($result, Browser::data($write($b, "{$url}/done", [], $id)), 'Ismételt kérés');
        Assert::same([$package], $result['package_ids']);
        $before = $w->snapshot();
        Browser::error($write($b, "{$url}/done"), 409, 'PACKAGE_DONE');
        Browser::error($write($b, "{$url}/receipts", $receipt('P-1', 2)), 409, 'PACKAGE_DONE');
        Browser::error($write($b, "{$url}/undo-arrival"), 409, 'PACKAGE_DONE');
        Assert::same('PACKAGE_DONE', Browser::data($b->get("{$url}/item?code=P-1"))['targets']['AVAILABLE']['obstacle']['code']);
        $w->assertUnchanged($before, 'Az elutasított művelet változást hagyott');
        Browser::data($write($b, "{$url}/reopen"));
        $shown = Browser::data($b->get($url));
        Assert::same(['ARRIVED', null, null], [$shown['status'], $shown['done_at'], $shown['done_by']]);
        Browser::data($write($b, "{$url}/receipts", $receipt('P-1', 2)));
        Browser::data($write($b, "{$url}/done"));
        Assert::same([10, 0], $w->stock($item, 'N'));
        Browser::data($write($b, "/api/shipments/{$w->shipmentOf($package)}/finish"));
        Browser::error($write($b, "{$url}/reopen"), 409, 'NOTICE_STATUS_NOT_ALLOWED');
    });

    $suite->integration('AC-161 Nyitott jelzéssel vagy áthelyezéssel a kolli nem kész, a válasz megnevezi az akadályt', static function (World $w) use ($login, $write): void {
        $w->example();
        $b = $login($w, 'warehouse_worker');
        $url = "/api/packages/{$w->openPackage}";
        $refused = static function (int $report, ?int $task) use ($w, $b, $write, $url): void {
            $before = $w->snapshot();
            foreach (['done', 'undo-arrival'] as $action) {
                $error = Browser::error($write($b, "{$url}/{$action}"), 409, 'PACKAGE_HAS_OPEN_NO_FIT');
                Assert::same(['items' => [['item_number' => 'P-1', 'report_id' => $report, 'transfer_id' => $task]]], $error['details'], $action);
            }
            $shown = Browser::data($b->get($url));
            Assert::same([true, $report, $task], [$shown['has_open_no_fit'], $shown['items'][0]['no_fit_report']['id'], $shown['items'][0]['no_fit_report']['transfer_id']]);
            $w->assertUnchanged($before, 'Az elutasított művelet változást hagyott');
        };
        $report = $w->reportNoFit();
        $refused($report, null);
        $task = $w->do('trouble_shooter', 'resolveNoFit', $report, 'B')->taskId;
        $refused($report, $task);
        $w->pickUp($task);
        $refused($report, $task);
        $w->do('warehouse_worker', 'confirmTransfer', $task, 'A', 'P-1', 'B', true);
        $shown = Browser::data($b->get($url));
        Assert::same([false, 'B', null, 'COMPLETED'], [
            $shown['has_open_no_fit'], $shown['items'][0]['standard_location'], $shown['items'][0]['obstacle'], $shown['items'][0]['no_fit_report']['transfer_status'],
        ]);
        Browser::data($write($b, "{$url}/done"));
    });

    // Előkészítés az example() után: elvárt akadály, jelezhető-e.
    $transfer = static fn (World $w) => $w->do('trouble_shooter', 'startTransfer', $w->column("SELECT id FROM items WHERE item_number = 'P-1'")[0], 'B');
    foreach ([
        'nincs akadály' => [static fn (World $w) => null, null, true],
        'nyitott jelzés' => [static fn (World $w) => $w->reportNoFit(), 'ITEM_HAS_NO_FIT_REPORT', false],
        'folyó áthelyezés' => [$transfer, 'ITEM_IN_TRANSFER', false],
        // A jelzés a standard hely állapotát nem vizsgálja, ezért az akadály ellenére is adható.
        'leltár a standard helyen' => [static fn (World $w) => $w->setLocationStatus('A', 'COUNTING'), 'LOCATION_STATUS_NOT_ALLOWED', true],
        'lezárt standard hely' => [static fn (World $w) => $w->setLocationStatus('A', 'LOCKED'), 'LOCATION_STATUS_NOT_ALLOWED', true],
        'kész kolli' => [static fn (World $w) => $w->do('warehouse_worker', 'finishPackage', $w->openPackage), 'PACKAGE_DONE', false],
        'visszavont átvétel' => [static fn (World $w) => $w->do('warehouse_worker', 'undoArrival', $w->openPackage), 'PACKAGE_NOT_ARRIVED', false],
        'befejezett szállítmány' => [static fn (World $w) => $w->finishShipment($w->shipmentOf($w->openPackage)), 'NOTICE_STATUS_NOT_ALLOWED', false],
        'kész kolli és folyó áthelyezés' => [static function (World $w) use ($transfer): void {
            $w->do('warehouse_worker', 'finishPackage', $w->openPackage);
            $transfer($w);
        }, 'ITEM_IN_TRANSFER', false],
    ] as $case => [$prepare, $code, $reportable]) {
        $suite->integration("AC-136 A kolliból betárolás akadálya a könyvelés hibájával azonos: {$case}", static function (World $w) use ($login, $write, $receipt, $prepare, $code, $reportable): void {
            $w->example();
            $prepare($w);
            $b = $login($w, 'warehouse_worker');
            $before = $w->snapshot();
            $shown = Browser::data($b->get("/api/packages/{$w->openPackage}/item?code=P-1"));
            $target = $shown['targets']['AVAILABLE'];
            Assert::same(['STORAGE', 'A', [], $code, $reportable], [
                $target['target_type'], $target['target'], $target['locations'], $target['obstacle']['code'] ?? null, $shown['can_report_no_fit'],
            ]);
            $w->assertUnchanged($before, 'Az olvasás változást hagyott');
            $response = $write($b, "/api/packages/{$w->openPackage}/receipts", $receipt('P-1', 1, ['location' => 'A']));
            if ($code === null) {
                Browser::data($response);
            } else {
                Assert::same($target['obstacle'], Browser::error($response, 409, $code) + ['details' => []]);
            }
            $report = $write($b, '/api/no-fit-reports', ['package_id' => $w->openPackage, 'item_code' => 'P-1', 'quantity' => 1]);
            Assert::same($reportable, $report->status === 200, "Jelzés: {$report->body}");
        });
    }

    $suite->integration('AC-136, AC-138 A standard helyen kívül máshová nincs könyvelés; jelzés alatt a kolli többi cikke és a sérült áru könyvelhető', static function (World $w) use ($login, $write, $receipt): void {
        $owner = $w->owner('T1');
        $items = [$w->stocked($owner, 'P-1', 'A', 1), $w->item($owner, 'P-2')];
        $w->location('B');
        $w->location('N', 'NEW_PART');
        $w->location('Z', 'BLOCKED');
        $package = $w->package($owner, [[$items[0], 60], [$items[1], 5]]);
        $b = $login($w, 'warehouse_worker');
        $url = "/api/packages/{$package}/receipts";
        $before = $w->snapshot();
        Assert::same(['expected_location' => 'A'], Browser::error($write($b, $url, $receipt('P-1', 20, ['location' => 'B'])), 409, 'WRONG_LOCATION')['details']);
        Browser::error($write($b, $url, $receipt('P-1', 20)), 409, 'WRONG_LOCATION');
        $w->assertUnchanged($before, 'Az elutasított betárolás változást hagyott');
        Browser::data($write($b, $url, $receipt('P-1', 20, ['location' => 'A'])));
        $report = Browser::data($write($b, '/api/no-fit-reports', ['package_id' => $package, 'item_code' => 'P-1', 'quantity' => 40]))['report_id'];
        Assert::same(['report_id' => $report], Browser::error($write($b, $url, $receipt('P-1', 1, ['location' => 'A'])), 409, 'ITEM_HAS_NO_FIT_REPORT')['details']);
        $targets = Browser::data($b->get("/api/packages/{$package}/item?code=P-1"))['targets'];
        Assert::same(['ITEM_HAS_NO_FIT_REPORT', null], [$targets['AVAILABLE']['obstacle']['code'], $targets['DAMAGED']['obstacle']]);
        Browser::data($write($b, $url, $receipt('P-1', 2, ['status' => 'DAMAGED', 'location' => 'Z'])));
        Browser::data($write($b, $url, $receipt('P-2', 5)));
        Assert::same([[21, 0], [2, 0], [5, 0]], [$w->stock($items[0], 'A'), $w->stock($items[0], 'Z', 'DAMAGED'), $w->stock($items[1], 'N')]);
    });

    $suite->integration('AC-137 A felajánlott helyek pontosan azok, ahová a könyvelés engedi; elöl a saját, legfeljebb tíz', static function (World $w) use ($login, $write, $receipt): void {
        [$owner, $foreign] = [$w->owner('T1'), $w->owner('T2')];
        $items = [$w->item($owner, 'P-1'), $w->item($owner, 'P-2'), $w->item($foreign, 'P-3')];
        $codes = [];
        foreach (['NEW_PART' => 'N', 'BLOCKED' => 'Z'] as $type => $prefix) {
            foreach (['SAJAT', 'MAS', 'IDEGEN', 'CEL', 'URES', 'ZART'] as $name) {
                $w->location($codes[$prefix][] = "{$prefix}-{$name}", $type);
            }
            $status = $type === 'NEW_PART' ? StockStatus::Available : StockStatus::Damaged;
            $w->receive($owner, $items[0], "{$prefix}-SAJAT", 5, $status);
            $w->receive($owner, $items[1], "{$prefix}-MAS", 5, $status);
            $w->receive($foreign, $items[2], "{$prefix}-IDEGEN", 5, $status);
            $w->setLocationStatus("{$prefix}-ZART", 'LOCKED');
        }
        // Rendszer szerint üres helyek, ahová idegen zárolás, illetve feloldás tart.
        $w->do('trouble_shooter', 'startBlock', 'N-IDEGEN', 'P-3', StockStatus::Available, 2, 'Z-CEL', StockStatus::Damaged);
        $w->do('trouble_shooter', 'startUnblock', 'Z-IDEGEN', 'P-3', StockStatus::Damaged, 2, 'N-CEL');
        $package = $w->package($owner, [[$items[0], 100]]);
        $b = $login($w, 'warehouse_worker');
        $targets = static fn (): array => Browser::data($b->get("/api/packages/{$package}/item?code=P-1"))['targets'];
        $shown = $targets();
        Assert::same([['N-SAJAT', 'N-URES'], ['Z-SAJAT', 'Z-URES']], array_column($shown, 'locations'));
        foreach (['AVAILABLE' => 'N', 'DAMAGED' => 'Z'] as $status => $prefix) {
            $allowed = array_filter($codes[$prefix], static fn (string $code): bool
                => $write($b, "/api/packages/{$package}/receipts", $receipt('P-1', 1, ['location' => $code, 'status' => $status]))->status === 200);
            Assert::same($shown[$status]['locations'], array_values($allowed), $status);
        }
        for ($i = 10; $i < 25; $i++) {
            $w->location("M-{$i}", 'NEW_PART');
        }
        Assert::same(10, count($targets()['AVAILABLE']['locations']));
        Assert::same('N-SAJAT', $targets()['AVAILABLE']['locations'][0]);
    });

    $suite->integration('AC-166 Kipakolásra váró kollik: azonos azonosítónál több találat, csak folyamatban lévő avizóból', static function (World $w) use ($login, $write): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        foreach ([true, true, false, true, true] as $arrived) {
            $packages[] = $w->package($owner, [[$item, 5]], $arrived);
        }
        $w->sql("UPDATE inbound_packages SET package_number = '70001' WHERE id IN (?, ?, ?, ?)", array_slice($packages, 0, 4));
        $w->sql("UPDATE inbound_packages SET arrived_at = '2030-01-01' WHERE id = ?", [$packages[0]]);
        $w->do('warehouse_worker', 'finishPackage', $packages[3]);
        $b = $login($w, 'warehouse_worker');
        $list = static fn (string $query = ''): array => Browser::data($b->get("/api/packages?status=ARRIVED{$query}"));
        $ids = static fn (array $data): array => [$data['total'], array_column($data['packages'], 'id')];
        Assert::same([2, [$packages[1], $packages[0]]], $ids($found = $list('&number=70001')), 'A legrégebben átvett elöl.');
        Assert::same(['SZ-2', 'SZ-1'], array_column($found['packages'], 'shipment_number'));
        Assert::same([3, [$packages[1], $packages[4], $packages[0]]], $ids($list()));
        Assert::same([0, []], $ids($list('&number=7000')), 'Az azonosító pontos egyezés.');
        Assert::same([3, [$packages[0]]], $ids($list('&page=2&size=2')));
        foreach (['', '?status=DONE', '?status=EXPECTED,ARRIVED', '?status[]=ARRIVED'] as $query) {
            Assert::same('status', Browser::error($b->get("/api/packages{$query}"), 422, 'INVALID_INPUT')['details']['field']);
        }
        Browser::data($write($b, "/api/packages/{$packages[1]}/undo-arrival"));
        Assert::same([1, [$packages[0]]], $ids($list('&number=70001')));
    });

    $suite->integration('AC-163 Beérkezett, betárolásra váró áru: tételenként számolva, kész kolli nélkül, a saját látókörrel', static function (World $w) use ($login): void {
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $w->location('N', 'NEW_PART');
        [$item, $other] = [$w->item($t1, 'P-1'), $w->item($t1, 'P-2')];
        $package = $w->package($t1, [[$item, 100], [$other, 5]]);
        $w->package($t1, [[$item, 7]]);
        $w->package($t1, [[$item, 1000]], false);
        $foreign = $w->package($t2, [[$foreignItem = $w->item($t2, 'P-1'), 3]]);
        $w->do('warehouse_worker', 'receive', $package, 'P-1', 'N', 30);
        $rows = static fn (Browser $b): array => array_map(
            static fn (array $r): array => [$r['item_id'], $r['pending_quantity'], $r['package_count']],
            Browser::data($b->get('/api/inbound/pending-items'))['items'],
        );
        $b = $login($w, 'warehouse_worker');
        Assert::same([[$item, 77, 2], [$other, 5, 1], [$foreignItem, 3, 1]], $rows($b));
        $page = Browser::data($b->get('/api/inbound/pending-items?page=2&size=2'));
        Assert::same([[$foreignItem], 3], [array_column($page['items'], 'item_id'), $page['total']]);
        $limited = $login($w, 'owner_user', $t2);
        Assert::same([[[$foreignItem, 3, 1]], 1], [$rows($limited), Browser::data($limited->get('/api/inbound/pending-items'))['total']]);
        $w->do('warehouse_worker', 'finishPackage', $package);
        Assert::same([[$item, 7, 1], [$foreignItem, 3, 1]], $rows($b));
        $w->do('warehouse_worker', 'finishPackage', $foreign);
        Assert::same([], $rows($limited));
        // Olvasni a készlet olvasásának jogával lehet, a szerepkör nevétől függetlenül.
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $actor = $w->actorOf($role, $t1);
            $allowed = $actor->can(Permission::StockView) || $actor->can(Permission::StockViewAll);
            $w->web()->account("v.{$role}", [$role], [$t1]);
            Assert::same($allowed ? 200 : 403, $w->web()->loggedIn("v.{$role}", 'mobile')->get('/api/inbound/pending-items')->status, $role);
        }
    });

    // ---------------------------------------------------------------- Hozzáférés

    $suite->integration('A request_id nélküli vagy hibás azonosítójú írás 422, változás nélkül', static function (World $w) use ($login, $arrival, $receipt, $routes): void {
        $owner = $w->owner('T1');
        $w->location('N', 'NEW_PART');
        $w->item($owner, 'P-2');
        $package = $w->package($owner, [[$w->item($owner, 'P-1'), 5]]);
        $ids = ['shipments' => $w->shipmentOf($package), 'packages' => $package, 'notices' => $w->noticeOf($package)];
        // Az azonosítón kívül minden mező helyes, így csak az lehet az elutasítás oka.
        $body = $receipt('P-1', 1) + $arrival('K-UJ') + [ 'item_codes' => ['P-2'], 'description' => 'Doboz'];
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
        Assert::same(9, $checked, 'Írások száma');
        foreach (['surplus_confirmed' => null, 'quantity' => '1', 'location' => null, 'item_code' => 5] as $field => $value) {
            $error = Browser::error($b->post("/api/packages/{$package}/receipts", [$field => $value, 'request_id' => Call::newRequestId()->value] + $body), 422, 'INVALID_INPUT');
            Assert::same($field, $error['details']['field']);
        }
        $w->assertUnchanged($before, 'Az elutasított kérés változást hagyott');
    });

    $suite->integration('AC-117 Az átvétel végpontjai a szükséges jog nélkül 403, változás nélkül', static function (World $w) use ($login, $arrival, $receipt, $routes): void {
        $owner = $w->owner('T1');
        $w->location('N', 'NEW_PART');
        $w->item($owner, 'P-2');
        $package = $w->package($owner, [[$w->item($owner, 'P-1'), 5]]);
        $ids = ['shipments' => $w->shipmentOf($package), 'packages' => $package, 'notices' => $w->noticeOf($package)];
        $body = $receipt('P-1', 1) + $arrival('K-UJ') + [ 'item_codes' => ['P-2'], 'description' => 'Doboz'];
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $actor = $w->actorOf($role, $owner);
            $b = $login($w, $role, $owner);
            $refused = 0;
            $before = $w->snapshot();
            foreach ($routes($w) as $route) {
                $needed = preg_match('~\A/api/(packages/\{id\}/lines|notices/\{id\}/packages)\z~', $route->pattern) === 1 ? Permission::InboundAuthorize : Permission::ReceiptConfirm;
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
                default => 16,
            }, $refused, "{$role}: elutasított végpontok");
        }
    });

    $suite->integration('AC-117 Idegen és nem létező szállítmány, kolli, avizó azonos 404; közösből csak a saját rész látszik', static function (World $w) use ($login, $write, $arrival, $receipt, $sharedNotice, $withLimitedReceiver, $routes): void {
        $w->zone();
        $withLimitedReceiver($w, static function () use ($w, $login, $write, $arrival, $receipt, $sharedNotice, $routes): void {
            [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
            $w->location('N', 'NEW_PART');
            $item = $w->item($t1, 'P-1');
            $w->item($t1, 'P-2');
            $foreign = $w->package($t1, [[$item, 5]]);
            $shared = $w->package($t1, [[$item, 5]]);
            [$ownNotice, $own] = $sharedNotice($w, $shared, $t2, 'K-T2');
            $b = $login($w, 'owner_user', $t2);
            $body = $receipt('P-1', 1) + $arrival('K-1') + [ 'item_codes' => ['P-2'], 'description' => 'Doboz'];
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
            Browser::error($write($b, "/api/shipments/{$shipment}/arrivals", $arrival('K-2')), 404, 'PACKAGE_NOT_FOUND');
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
            Assert::same(0, Browser::data($b->get('/api/packages?status=ARRIVED'))['total'], 'Idegen kolli a várakozók között sem számít.');
            $result = Browser::data($write($b, "/api/shipments/{$shipment}/arrivals", $arrival('K-T2')));
            Assert::same([['id' => $ownNotice, 'status' => 'RECEIVING']], $result['notices']);
            $waiting = Browser::data($b->get('/api/packages?status=ARRIVED'));
            Assert::same([1, [$own]], [$waiting['total'], array_column($waiting['packages'], 'id')]);
            Assert::same(0, Browser::data($b->get('/api/packages?status=ARRIVED&number=K-2'))['total']);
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
            $w->do('warehouse_worker', 'finishPackage', $newer);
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
        $w->location('N', 'NEW_PART');
        $item = $w->item($owner, 'P-1');
        $package = $w->package($owner, [[$item, 5]]);
        $w->do('warehouse_worker', 'receive', $package, 'P-1', 'N', 1);
        $shipment = $w->shipmentOf($package);
        $b = $login($w, 'warehouse_worker');
        $urls = [
            '/api/shipments', "/api/shipments/{$shipment}", "/api/shipments/{$shipment}/differences", "/api/packages/{$package}",
            "/api/packages/{$package}/item?code=P-1", "/api/packages/{$package}/receipts",
            '/api/packages?status=ARRIVED', '/api/inbound/pending-items',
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
            $w->location("N-{$i}", 'NEW_PART');
            $extraPackage($w, $package, "K-X{$i}", [[$item, 2], [$item, 3]]);
            $w->sql("INSERT INTO inbound_lines (package_id, owner_id, item_id, origin, purchase_order_number, purchase_order_line, expected_quantity)
                VALUES (?, ?, ?, 'ADVISED', '4500000003', ?, 1)", [$package, $owner, $w->item($owner, "P-X{$i}"), (string) $i]);
            $i % 2 === 0 && $w->arrive($shipment, "K-X{$i}");
            $w->do('warehouse_worker', 'receive', $package, "P-X{$i}", "N-{$i}", 1);
        }
        Assert::same($few, $measure());
        Assert::true(max($few) <= 20, 'Túl sok lekérdezés: ' . json_encode($few));
    });
};
