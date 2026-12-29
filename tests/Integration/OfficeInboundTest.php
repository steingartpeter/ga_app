<?php

declare(strict_types=1);

use App\Core\Response;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\Browser;
use Tests\Support\Call;
use Tests\Support\Inbox;
use Tests\Support\Suite;
use Tests\Support\World;

/**
 * Az irodai beérkeztetés oldalainak adatai és írási végpontjai a teljes webalkalmazáson át (spec-04, I1, I2, I4, I6;
 * docs/api.md, „Irodai beérkeztetés”). A sablonok helyett a tests/fixtures/views írja ki az átadott változókat.
 * Minden adat kitalált.
 */
return static function (Suite $suite): void {
    $missing = 999_999_999;
    /** Belépett böngésző, amely az oldalaknál a sablon változóit kapja meg. @param string|list<string> $roles */
    $login = static function (World $w, string|array $roles, int ...$owners): Browser {
        $web = $w->web();
        $name = 'iroda.' . ($w->count('users') + 1);
        $web->account($name, (array) $roles, $owners);
        $entered = $web->loggedIn($name);
        $b = new Browser($web->services(views: __DIR__ . '/../fixtures/views')->kernel, '192.0.2.1');
        [$b->cookie, $b->csrf, $b->expectedUser] = [$entered->cookie, $entered->csrf, $entered->expectedUser];

        return $b;
    };
    $page = static function (Browser $b, string $url): array {
        $response = $b->get($url);
        Assert::same(200, $response->status, "{$url}: {$response->body}");

        return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    };
    $write = static fn (Browser $b, string $url, array $body = [], ?string $id = null): Response
        => $b->post($url, $body + ['request_id' => $id ?? Call::newRequestId()->value]);
    /** Az írások törzse érvényes adattal; a kulcs jogosultsága. */
    $writes = [
        'inbound.resolve' => [
            '/api/notices/{id}/close' => ['note' => 'Rendben'],
            '/api/notices/{id}/reopen' => [],
            '/api/notices/{id}/cancel' => ['reason' => 'Téves'],
            '/api/shipments/{id}/close-not-arrived' => ['note' => 'Nem jött'],
            '/api/shipments/{id}/cancel' => ['reason' => 'Téves'],
            '/api/receipts/{id}/correct' => ['quantity' => 1, 'reason' => 'Elszámolás'],
        ],
        'inbound.authorize' => ['/api/unknown-goods/{id}/resolve' => ['note' => 'Visszavitték']],
        'interface.manage' => ['/api/inbound-files/{id}/restart' => [], '/api/inbound-files/{id}/reject' => ['reason' => 'Rossz']],
        'item.manage' => ['/api/items' => ['owner_id' => $missing, 'item_number' => 'X-1', 'name' => 'Próba']],
    ];
    $noFields = static function (array $fields, array $rows): void {
        foreach ($rows as $row) {
            Assert::same([], array_values(array_intersect($fields, array_keys($row))));
        }
    };
    /** Közös, hibás fájl: T1 és T2 egy-egy ismeretlen cikke. @return array{int, int, int} T1, T2, fájl */
    $failedFile = static function (World $w): array {
        [$t1, $t2] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments', [';9001;DEMO100' => ';9001;uj-9', ';8001;DEMO100' => ';8001;uj-8']));
        Assert::same(1, $w->inbox()->run()->failed);

        return [$t1, $t2, $w->inbox()->file()['id']];
    };
    /** Kolli P-1 cikkel (10 várt); az átvétele az N helyen 6 darab, az avizó eltérésre vár. @return array{int, int} tulajdonos, kolli */
    $discrepancy = static function (World $w): array {
        $owner = $w->owner('T1');
        $w->location('N', 'NEW_PART');
        $package = $w->package($owner, [[$w->item($owner, 'P-1'), 10]]);
        $w->do('warehouse_worker', 'receive', $package, 'P-1', 'N', 6);
        $w->finishShipment($w->shipmentOf($package));

        return [$owner, $package];
    };

    // ---------------------------------------------------------------- Jogosultság

    $suite->integration('Oldalak és írások szerepkörönként: jog nélkül 403, joggal a nem létező rekord 404', static function (World $w) use ($login, $page, $write, $writes, $missing, $discrepancy): void {
        [$owner, $package] = $discrepancy($w);
        $shipment = $w->shipmentOf($package);
        $granted = [
            'inbound.resolve' => ['trouble_shooter', 'warehouse_manager'],
            'inbound.authorize' => ['trouble_shooter', 'warehouse_manager'],
            'interface.manage' => ['admin'],
            'item.manage' => ['admin', 'purchaser', 'purchasing_manager'],
        ];
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $b = $login($w, $role, $owner);
            foreach (['/inbound', '/inbound/pending', "/inbound/shipments/{$shipment}", "/inbound/packages/{$package}", '/inbound/files'] as $url) {
                $page($b, $url);
            }
            $canManageItems = in_array($role, $granted['item.manage'], true);
            Assert::same($canManageItems ? 200 : 403, $b->get('/items/new')->status, "{$role}: /items/new");
            $before = $w->snapshot();
            foreach ($writes as $permission => $endpoints) {
                foreach ($endpoints as $url => $body) {
                    $response = $write($b, str_replace('{id}', (string) $missing, $url), $body);
                    in_array($role, $granted[$permission], true)
                        ? Assert::same(404, $response->status, "{$role}: {$url} {$response->body}")
                        : Browser::error($response, 403, 'FORBIDDEN');
                }
            }
            $w->assertUnchanged($before, "{$role}: változás maradt");
        }
    });

    $suite->integration('Hiányzó vagy hibás request_id 422 a szerződés szerinti írásokon, változás nélkül', static function (World $w) use ($login, $writes): void {
        $b = $login($w, 'warehouse_manager');
        $before = $w->snapshot();
        foreach ($writes['inbound.resolve'] + $writes['inbound.authorize'] as $url => $body) {
            foreach ([[], ['request_id' => null], ['request_id' => 5], ['request_id' => 'nem-uuid']] as $id) {
                $error = Browser::error($b->post(str_replace('{id}', '1', $url), $id + $body), 422, 'INVALID_INPUT');
                Assert::same('request_id', $error['details']['field'], $url);
            }
        }
        $w->assertUnchanged($before, 'Az elutasított kérés változást hagyott');
    });

    $suite->integration('Idegen és nem létező szállítmány, kolli és fájl oldala azonos 404', static function (World $w) use ($login, $page, $failedFile, $discrepancy, $missing): void {
        [$t1, , $file] = $failedFile($w);
        $w->location('N', 'NEW_PART');
        $package = $w->package($t1, [[$w->item($t1, 'P-1'), 5]]);
        $stranger = $login($w, 'owner_user', $w->owner('T3'));
        $own = $login($w, 'owner_user', $t1);
        foreach (['shipments' => $w->shipmentOf($package), 'packages' => $package, 'files' => $file] as $kind => $id) {
            [$foreign, $none] = [$stranger->get("/inbound/{$kind}/{$id}"), $stranger->get("/inbound/{$kind}/{$missing}")];
            Assert::same([404, 404, $none->body], [$foreign->status, $none->status, $foreign->body], $kind);
            $page($own, "/inbound/{$kind}/{$id}");
        }
        foreach (['/inbound' => 'shipments', '/inbound/pending' => 'items', '/inbound/files' => 'files'] as $url => $key) {
            $list = $page($stranger, $url)['list'];
            Assert::same([[], 0], [$list[$key], $list['total']], $url);
        }
    });

    $suite->integration('Korlátozott látókörű jogosultnál az idegen és a nem létező rekord írása azonos 404', static function (World $w) use ($login, $write, $writes, $discrepancy, $missing): void {
        [, $package] = $discrepancy($w);
        $w->do('trouble_shooter', 'reopen', $w->noticeOf($package));
        $ids = [
            'notices' => $w->noticeOf($package), 'shipments' => $w->shipmentOf($package),
            'receipts' => $w->column('SELECT id FROM inbound_receipts')[0],
            'unknown-goods' => $w->do('warehouse_worker', 'reportUnknownGoods', $w->noticeOf($package), 'Doboz', 1)->unknownGoodsId,
        ];
        $codes = "('inbound.resolve', 'inbound.authorize')";
        $w->sql("INSERT INTO role_permissions SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'owner_user' AND p.code IN {$codes}");
        try {
            $b = $login($w, 'owner_user', $w->owner('T2'));
            $before = $w->snapshot();
            foreach ($writes['inbound.resolve'] + $writes['inbound.authorize'] as $url => $body) {
                [$foreign, $none] = array_map(
                    static fn (int $id): Response => $write($b, str_replace('{id}', (string) $id, $url), $body),
                    [$ids[explode('/', $url)[2]], $missing],
                );
                Assert::same([404, 404, $none->body], [$foreign->status, $none->status, $foreign->body], $url);
            }
            $w->assertUnchanged($before, 'Az idegen rekord megváltozott');
        } finally {
            $w->sql("DELETE rp FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id
                WHERE r.code = 'owner_user' AND p.code IN {$codes}");
        }
    });

    // ---------------------------------------------------------------- Olvasás

    $suite->integration('AC-147 Közös szállítmány és fájl a tulajdonos szemével: csak a saját adat, megjegyzés és indok nélkül', static function (World $w) use ($login, $page, $failedFile): void {
        [$t1, $t2] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments'));
        Assert::same(1, $w->inbox()->run()->processed);
        $shipment = $w->column("SELECT id FROM inbound_shipments WHERE shipment_number = '500001'")[0];
        $w->do('warehouse_manager', 'closeNotArrived', $shipment, 'Titkos megjegyzés');
        $file = $w->inbox()->file()['id'];
        $w->sql("UPDATE inbound_files SET status = 'REJECTED', rejection_reason = 'Titkos indok', rejected_by = ? WHERE id = ?", [$w->userId(), $file]);

        $user = $login($w, 'owner_user', $t2);
        $seen = $page($user, "/inbound/shipments/{$shipment}");
        Assert::same([[$t2, 'CLOSED', null]], array_map(
            static fn (array $n): array => [$n['owner_id'], $n['status'], $n['closing_note']],
            $seen['shipment']['notices'],
        ));
        Assert::true($seen['shipment']['notices'][0]['closed_at'] !== null, 'A lezárás ideje látszik.');
        Assert::same([['70002'], ['70002']], [
            array_column($seen['shipment']['packages'], 'package_number'),
            array_column($seen['differences']['missing_packages'], 'package_number'),
        ]);
        $files = $page($user, '/inbound/files')['list'];
        Assert::same([1, null, [$t2]], [$files['total'], $files['files'][0]['rejection_reason'], array_column($files['files'][0]['owners'], 'id')]);
        $one = $page($user, "/inbound/files/{$file}")['file'];
        Assert::same([null, [$t2]], [$one['rejection_reason'], array_column($one['owners'], 'id')]);
        Assert::true(array_key_exists('rejection_reason', $one), 'A kulcs megmarad.');
        foreach (["/inbound/shipments/{$shipment}", '/inbound', '/inbound/files', "/inbound/files/{$file}"] as $url) {
            foreach (['Titkos', '70001', '"T1"'] as $hidden) {
                Assert::notContains($hidden, $user->get($url)->body, $url);
            }
        }

        $all = $login($w, 'auditor');
        Assert::same(['Titkos megjegyzés', 'Titkos megjegyzés'], array_column($page($all, "/inbound/shipments/{$shipment}")['shipment']['notices'], 'closing_note'));
        Assert::same('Titkos indok', $page($all, "/inbound/files/{$file}")['file']['rejection_reason']);
        Assert::same([$t1, $t2], array_column($page($all, '/inbound/files')['list']['files'][0]['owners'], 'id'));
    });

    $suite->integration('Az oldalak listái a JSON-végpontokéval azonosak, a szűrő a kért állapotokat adja vissza', static function (World $w) use ($login, $page, $discrepancy): void {
        [$owner] = $discrepancy($w);
        [$item] = $w->column('SELECT id FROM items');
        $w->package($owner, [[$item, 3]]);
        $w->package($owner, [[$item, 4]], arrived: false);
        $b = $login($w, 'warehouse_manager');
        foreach (['', '?status=DISCREPANCY', '?status=ANNOUNCED,RECEIVING&q=sz-2', '?page=2&size=1'] as $query) {
            Assert::same(Browser::data($b->get("/api/shipments{$query}")), $page($b, "/inbound{$query}")['list'], $query);
        }
        Assert::same(['status' => [], 'q' => null], $page($b, '/inbound')['filter']);
        Assert::same(['status' => ['ANNOUNCED', 'RECEIVING'], 'q' => 'sz-2'], $page($b, '/inbound?status=ANNOUNCED,RECEIVING&q=sz-2')['filter']);
        Assert::same(['SZ-1'], array_column($page($b, '/inbound?status=DISCREPANCY')['list']['shipments'], 'shipment_number'));
        $pending = $page($b, '/inbound/pending')['list'];
        Assert::same(Browser::data($b->get('/api/inbound/pending-items')), $pending);
        Assert::same([['P-1', 3]], array_map(static fn (array $i): array => [$i['item_number'], $i['pending_quantity']], $pending['items']));
    });

    $suite->integration('AC-178 Kolli tételekkel és átvételekkel; érték csak inbound.view_value joggal, a mobil válaszokban sosem', static function (World $w) use ($login, $page, $discrepancy, $noFields): void {
        [$owner, $package] = $discrepancy($w);
        $value = ['value_amount', 'value_currency'];
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $b = $login($w, $role, $owner);
            $seen = $page($b, "/inbound/packages/{$package}");
            [$line] = $seen['package']['lines'];
            Assert::same(['P-1', 10, 6, '4500000001', '000010'], [
                $line['item_number'], $line['expected_quantity'], $line['received_quantity'], $line['purchase_order_number'], $line['purchase_order_line'],
            ]);
            Assert::same(['MANUAL', 'K-1', [6]], [$seen['package']['source'], $seen['package']['package_number'], array_column($seen['receipts'], 'quantity')]);
            if (in_array($role, ['admin', 'purchaser', 'purchasing_manager'], true)) {
                Assert::same(['12.50', 'EUR'], [$line['value_amount'], $line['value_currency']], $role);
            } else {
                $noFields($value, $seen['package']['lines']);
                foreach (['12.50', 'EUR', 'value_'] as $text) {
                    Assert::notContains($text, $b->get("/inbound/packages/{$package}")->body, $role);
                }
            }
            Assert::notContains('value_', $b->get("/inbound/shipments/{$w->shipmentOf($package)}")->body, $role);
        }

        // AC-135: az admin az értéket is láthatja, a mobil végpontok neki sem adják.
        $w->do('warehouse_manager', 'closeDiscrepancy', $w->noticeOf($package), 'Lezáró szöveg');
        $admin = $login($w, 'admin');
        foreach (["/api/packages/{$package}", '/api/shipments', "/api/shipments/{$w->shipmentOf($package)}", "/api/shipments/{$w->shipmentOf($package)}/differences"] as $url) {
            $body = $admin->get($url)->body;
            Browser::data($admin->get($url));
            foreach (['value_', '12.50', 'Lezáró', 'closing_note', 'resolution_note', 'purchase_order'] as $text) {
                Assert::notContains($text, $body, $url);
            }
        }
        Assert::true(!array_key_exists('source', Browser::data($admin->get("/api/packages/{$package}"))), 'A kolli válasza bővült.');
    });

    $suite->integration('Hibás szűrő és lapszám 422 minden lapozott oldalon', static function (World $w) use ($login, $page, $failedFile): void {
        [, , $file] = $failedFile($w);
        $b = $login($w, 'admin');
        foreach (['/inbound', '/inbound/pending', '/inbound/files', "/inbound/files/{$file}"] as $url) {
            foreach (['page=0', 'page=x', 'page=-1', 'size=0', 'size=201', 'page[]=1', 'page=9999999999'] as $query) {
                Assert::same(422, $b->get("{$url}?{$query}")->status, "{$url}?{$query}");
            }
            $page($b, "{$url}?page=9&size=200");
        }
        foreach (['/inbound?status=X', '/inbound?status=DISCREPANCY,', '/inbound?status=FAILED', '/inbound?q[]=a', '/inbound/files?status=X', '/inbound/files?status=FAILED,REJECTED', '/inbound/files?status[]=FAILED'] as $url) {
            Assert::same(422, $b->get($url)->status, $url);
        }
    });

    // ---------------------------------------------------------------- Fájlok és cikkfelvétel

    $suite->integration('AC-146 Fájllista és hibák lapozva; az újraindított fájl várakozik, a hibái láthatók maradnak', static function (World $w) use ($login, $page, $failedFile): void {
        [, , $file] = $failedFile($w);
        $w->inbox()->put('jo.csv', Inbox::fixture());
        Assert::same(1, $w->inbox()->run()->processed);
        $b = $login($w, 'admin');
        $list = $page($b, '/inbound/files?size=1&page=2')['list'];
        Assert::same([[$file], 2, 2, 1], [array_column($list['files'], 'id'), $list['page'], $list['total'], $list['size']]);
        $failed = $page($b, '/inbound/files?status=FAILED');
        Assert::same([[$file], 1, ['status' => 'FAILED']], [array_column($failed['list']['files'], 'id'), $failed['list']['total'], $failed['filter']]);
        Assert::same(['status' => null], $page($b, '/inbound/files')['filter']);

        $rows = static fn (string $query = ''): array => $page($b, "/inbound/files/{$file}{$query}")['file']['errors'];
        Assert::same([2, 2], [count($rows()['rows']), $rows()['total']]);
        Assert::same([1, 2, 2], [count($rows('?size=1&page=2')['rows']), $rows('?size=1&page=2')['total'], $rows('?size=1&page=2')['page']]);

        Assert::same(['id' => $file, 'status' => 'RECEIVED'], Browser::data($b->post("/api/inbound-files/{$file}/restart")));
        foreach (['restart' => [], 'reject' => ['reason' => 'Rossz']] as $action => $body) {
            Assert::same('RECEIVED', Browser::error($b->post("/api/inbound-files/{$file}/{$action}", $body), 409, 'FILE_STATUS_NOT_ALLOWED')['details']['status']);
        }
        Assert::same(['RECEIVED', 2], [$page($b, "/inbound/files/{$file}")['file']['status'], $rows()['total']]);

        // A második próbálkozás hibái kerülnek előre.
        Assert::same(1, $w->inbox()->run()->failed);
        Assert::same([2, 1], array_values(array_unique(array_column($rows()['rows'], 'attempt'))));
        foreach ([[], ['reason' => ''], ['reason' => ' '], ['reason' => 5], ['reason' => str_repeat('x', 501)]] as $body) {
            Browser::error($b->post("/api/inbound-files/{$file}/reject", $body), 422, 'INVALID_INPUT');
        }
        Assert::same(['id' => $file, 'status' => 'REJECTED'], Browser::data($b->post("/api/inbound-files/{$file}/reject", ['reason' => 'Rossz fájl'])));
        Assert::same('Rossz fájl', $page($b, "/inbound/files/{$file}")['file']['rejection_reason']);
    });

    $suite->integration('AC-147 Közös fájl hibái: a sorok és az összdarabszám is csak a sajátokról szól, a tulajdonos nélküli sor rejtett', static function (World $w) use ($login, $page): void {
        [$t1, $t2] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments', [
            ';4;620EUR' => ';4,5;620EUR', ';10;1200' => ';10,5;1200', '10001;900220300116' => '99999;900220300116',
        ]));
        Assert::same(1, $w->inbox()->run()->failed);
        $file = $w->inbox()->file()['id'];
        $ids = static fn (string $where): array => $w->column("SELECT id FROM inbound_file_errors WHERE {$where} ORDER BY id");
        [$all, $own, $none] = [$ids('1 = 1'), $ids("owner_id = {$t1}"), $ids('owner_id IS NULL')];
        Assert::true($own !== [] && $none !== [] && $ids("owner_id = {$t2}") !== [], 'A mintában mindhárom fajta sor kell.');
        foreach (['purchaser' => $own, 'owner_user' => $own, 'auditor' => $all] as $role => $expected) {
            $b = $login($w, $role, $t1);
            $errors = $page($b, "/inbound/files/{$file}")['file']['errors'];
            Assert::same([$expected, count($expected)], [array_column($errors['rows'], 'id'), $errors['total']], $role);
            // A lapozás mellett is a teljes, de csak látható darabszám jelenik meg.
            $beyond = $page($b, "/inbound/files/{$file}?size=1&page=200")['file']['errors'];
            Assert::same([[], count($expected)], [$beyond['rows'], $beyond['total']], $role);
        }
    });

    $suite->integration('AC-176 Az ismeretlen cikk sora a kezelőnek kitölthető, másnak nem; az űrlap kezdőértékei', static function (World $w) use ($login, $page, $failedFile, $missing): void {
        [$t1, $t2, $file] = $failedFile($w);
        $new = static fn (Browser $b): array => array_map(
            static fn (array $e): array => [$e['owner_id'], $e['new_item']],
            $page($b, "/inbound/files/{$file}")['file']['errors']['rows'],
        );
        [$own, $other] = [['owner_id' => $t1, 'item_number' => 'UJ-9'], ['owner_id' => $t2, 'item_number' => 'UJ-8']];
        Assert::same([[$t1, $own]], $new($buyer = $login($w, 'purchaser', $t1)));
        Assert::same([[$t1, null]], $new($login($w, 'owner_user', $t1)));
        Assert::same([[$t1, $own], [$t2, $other]], $new($manager = $login($w, 'purchasing_manager')));
        Assert::same([[$t1, null], [$t2, null]], $new($login($w, 'warehouse_manager')));
        // Mindent lát, de csak a hozzárendelt tulajdonoshoz vehet fel cikket.
        Assert::same([[$t1, null], [$t2, $other]], $new($login($w, ['purchaser', 'auditor'], $t2)));

        $form = static fn (Browser $b, string $query = ''): array => $page($b, "/items/new{$query}");
        $empty = ['owner_id' => null, 'item_number' => null, 'file_id' => null];
        Assert::same([[$t1], $empty], [array_column($form($buyer)['owners'], 'id'), $form($buyer)['prefill']]);
        Assert::same(['id', 'code', 'name'], array_keys($form($buyer)['owners'][0]));
        Assert::same(
            ['owner_id' => $t1, 'item_number' => 'UJ-9', 'file_id' => $file],
            $form($buyer, "?owner_id={$t1}&item_number=uj-9&file_id={$file}")['prefill'],
        );
        foreach ([
            "owner_id={$t2}&item_number=%20&file_id={$missing}", 'owner_id=x&file_id=-1', 'owner_id[]=1&item_number[]=a&file_id[]=1',
            'item_number=' . str_repeat('x', 65), 'item_number=a%0Ab', 'owner_id=99999999999999999999&file_id=99999999999999999999',
        ] as $query) {
            Assert::same($empty, $form($buyer, "?{$query}")['prefill'], $query);
        }
        $stranger = $login($w, 'purchaser', $w->owner('T3'));
        Assert::same($empty, $form($stranger, "?file_id={$file}&owner_id={$t1}")['prefill'], 'Idegen fájl');

        $w->sql("UPDATE owners SET status = 'INACTIVE' WHERE id = ?", [$t2]);
        Assert::same([[$t1, $own], [$t2, null]], $new($manager));
        Assert::true(!in_array($t2, array_column($form($manager)['owners'], 'id'), true), 'Az inaktív tulajdonos választható.');
        foreach ([null, str_repeat('x', 65), '   '] as $value) {
            $w->sql('UPDATE inbound_file_errors SET received_value = ? WHERE owner_id = ?', [$value, $t1]);
            Assert::same([[$t1, null], [$t2, null]], $new($manager), 'Cikkszámnak nem használható érték');
        }
    });

    $suite->integration('AC-151 Cikkfelvétel: nagybetűs cikkszám, idegen tulajdonos 404, foglalt cikkszám és vonalkód 409', static function (World $w) use ($login, $missing): void {
        [$t1, $t2] = [$w->owner('T1'), $w->owner('T2')];
        $b = $login($w, 'purchaser', $t1);
        $body = static fn (array $changes = []): array => $changes + ['owner_id' => $t1, 'item_number' => 'ab-1', 'name' => 'Olajszűrő', 'barcode' => '590001'];
        $created = Browser::data($b->post('/api/items', $body()), 201);
        Assert::same(['owner_id' => $t1, 'item_number' => 'AB-1', 'item_name' => 'Olajszűrő'], array_diff_key($created, ['item_id' => 1]));
        Assert::same([$created['item_id']], $w->column("SELECT id FROM items WHERE item_number = 'AB-1'"));
        Browser::error($b->post('/api/items', $body()), 409, 'ITEM_NUMBER_EXISTS');
        Browser::error($b->post('/api/items', $body(['item_number' => 'AB-2'])), 409, 'ITEM_BARCODE_EXISTS');
        $foreign = Browser::error($b->post('/api/items', $body(['owner_id' => $t2])), 404, 'OWNER_NOT_FOUND');
        Assert::same($foreign, Browser::error($b->post('/api/items', $body(['owner_id' => $missing])), 404, 'OWNER_NOT_FOUND'));
        foreach ([['owner_id' => (string) $t1], ['item_number' => ' '], ['item_number' => str_repeat('x', 65)], ['name' => ''], ['name' => null], ['barcode' => ' '], ['barcode' => 5]] as $changes) {
            Browser::error($b->post('/api/items', $body($changes)), 422, 'INVALID_INPUT');
        }
        Browser::data($b->post('/api/items', $body(['item_number' => 'AB-3', 'barcode' => null])), 201);
        $w->sql("UPDATE owners SET status = 'INACTIVE' WHERE id = ?", [$t1]);
        Browser::error($b->post('/api/items', $body(['item_number' => 'AB-4', 'barcode' => null])), 409, 'OWNER_INACTIVE');
        Assert::same(2, $w->count('items'));
    });

    // ---------------------------------------------------------------- Avizó és szállítmány

    $suite->integration('AC-148 Eltérés lezárása: megjegyzés és lezárt jelzés kell; egy visszajelzés készül, ismétlésnél is', static function (World $w) use ($login, $page, $write, $discrepancy): void {
        [$owner, $package] = $discrepancy($w);
        $w->inbox()->outboundChannel('ki', $owner);
        [$notice, $shipment] = [$w->noticeOf($package), $w->shipmentOf($package)];
        $b = $login($w, 'trouble_shooter');
        Browser::data($write($b, "/api/notices/{$notice}/reopen"));
        $goods = $w->do('warehouse_worker', 'reportUnknownGoods', $notice, 'Címke nélküli doboz', 2)->unknownGoodsId;
        $w->finishShipment($shipment);

        $before = $w->snapshot();
        foreach ([[], ['note' => ''], ['note' => "\u{a0}"], ['note' => 1], ['note' => "két\nsor"], ['note' => str_repeat('x', 501)]] as $body) {
            Browser::error($write($b, "/api/notices/{$notice}/close", $body), 422, 'INVALID_INPUT');
            Browser::error($write($b, "/api/unknown-goods/{$goods}/resolve", $body), 422, 'INVALID_INPUT');
        }
        Browser::error($write($b, "/api/notices/{$notice}/close", ['note' => 'Hiány'], 'nem-uuid'), 422, 'INVALID_INPUT');
        Browser::error($write($b, "/api/notices/{$notice}/close", ['note' => 'Hiány']), 409, 'UNKNOWN_GOODS_OPEN');
        $w->assertUnchanged($before, 'Az elutasított lezárás változást hagyott');

        $id = Call::newRequestId()->value;
        $answer = Browser::data($write($b, "/api/unknown-goods/{$goods}/resolve", ['note' => 'Visszavitték'], $id));
        Assert::same($answer, Browser::data($write($b, "/api/unknown-goods/{$goods}/resolve", ['note' => 'Visszavitték'], $id)));
        Assert::same([$goods, [['id' => $notice, 'status' => 'DISCREPANCY']]], [$answer['unknown_goods_id'], $answer['notices']]);
        Browser::error($write($b, "/api/unknown-goods/{$goods}/resolve", ['note' => 'Újra']), 409, 'UNKNOWN_GOODS_CLOSED');
        $logged = array_map(static fn (array $row): array => [
            $row['user_id'], $row['owner_id'], $row['entity_id'], $row['request_id'],
            json_decode($row['old_values'], true), json_decode($row['new_values'], true),
        ], $w->rows("SELECT * FROM audit_log WHERE entity_type = 'inbound_unknown_goods'"));
        // A MySQL a JSON kulcsait hossz szerint rendezi.
        Assert::same([[$b->expectedUser, $owner, $goods, $id, ['status' => 'OPEN'], ['note' => 'Visszavitték', 'status' => 'RESOLVED']]], $logged);
        $id = Call::newRequestId()->value;
        $closed = Browser::data($write($b, "/api/notices/{$notice}/close", ['note' => 'Hiány'], $id));
        Assert::same(['shipment_id' => $shipment, 'notices' => [['id' => $notice, 'status' => 'CLOSED']]], array_slice($closed, 0, 2));
        Assert::same($closed, Browser::data($write($b, "/api/notices/{$notice}/close", ['note' => 'Hiány'], $id)));
        Browser::error($write($b, "/api/notices/{$notice}/close", ['note' => 'Más'], $id), 409, 'REQUEST_ID_REUSED');
        Browser::error($write($b, "/api/notices/{$notice}/close", ['note' => 'Hiány']), 409, 'NOTICE_STATUS_NOT_ALLOWED');
        Assert::same(1, $w->count('outbox_messages'));

        // A lezárt jelzés az oldalon megmarad, a megjegyzése csak a mindent látónak; a mobil válasz csak a nyitottat adja.
        $note = static fn (Browser $b): array => array_map(
            static fn (array $g): array => [$g['id'], $g['status'], $g['resolution_note']],
            $page($b, "/inbound/shipments/{$shipment}")['differences']['unknown_goods'],
        );
        Assert::same([[$goods, 'RESOLVED', 'Visszavitték']], $note($b));
        Assert::same([[$goods, 'RESOLVED', null]], $note($user = $login($w, 'owner_user', $owner)));
        Assert::notContains('Visszavitt', $user->get("/inbound/shipments/{$shipment}")->body);
        Assert::same([], Browser::data($b->get("/api/shipments/{$shipment}/differences"))['unknown_goods']);
    });

    $suite->integration('AC-177 Más állapotú avizón minden lezáró művelet 409, változás nélkül', static function (World $w) use ($login, $page, $write, $discrepancy): void {
        [$owner, $package] = $discrepancy($w);
        $item = $w->column('SELECT id FROM items')[0];
        $packages = [
            'DISCREPANCY' => $package,
            'RECEIVING' => $w->package($owner, [[$item, 5]]),
            'ANNOUNCED' => $w->package($owner, [[$item, 5]], arrived: false),
            'CLOSED' => $closed = $w->package($owner, [[$item, 5]], arrived: false),
        ];
        $w->do('warehouse_manager', 'closeNotArrived', $w->shipmentOf($closed), 'Nem jött');
        $b = $login($w, 'warehouse_manager');
        $allowed = [
            'notices/%d/close' => 'DISCREPANCY', 'notices/%d/reopen' => 'DISCREPANCY', 'notices/%d/cancel' => 'RECEIVING',
            'shipments/%d/close-not-arrived' => 'ANNOUNCED', 'shipments/%d/cancel' => 'ANNOUNCED',
        ];
        $before = $w->snapshot();
        foreach ($packages as $status => $id) {
            Assert::same($status, $page($b, "/inbound/shipments/{$w->shipmentOf($id)}")['shipment']['notices'][0]['status']);
            foreach ($allowed as $url => $state) {
                if ($state === $status) {
                    continue;
                }
                $target = str_starts_with($url, 'notices') ? $w->noticeOf($id) : $w->shipmentOf($id);
                Browser::error($write($b, '/api/' . sprintf($url, $target), ['note' => 'x', 'reason' => 'x']), 409, 'NOTICE_STATUS_NOT_ALLOWED');
            }
        }
        $w->assertUnchanged($before, 'Az elutasított művelet változást hagyott');
    });

    $suite->integration('Visszaadás, kézi avizó megszüntetése, meg nem érkezett szállítmány lezárása és visszavonása; ismétlésnél azonos válasz', static function (World $w) use ($login, $write, $discrepancy): void {
        [$owner, $package] = $discrepancy($w);
        $item = $w->column('SELECT id FROM items')[0];
        [$late, $wrong] = [$w->package($owner, [[$item, 5]], arrived: false), $w->package($owner, [[$item, 5]], arrived: false)];
        $manual = $w->package($owner, [[$item, 5]]);
        $b = $login($w, 'trouble_shooter');
        foreach ([
            ["/api/notices/{$w->noticeOf($package)}/reopen", [], $package, 'RECEIVING'],
            ["/api/shipments/{$w->shipmentOf($late)}/close-not-arrived", ['note' => 'Nem jött'], $late, 'CLOSED'],
            ["/api/shipments/{$w->shipmentOf($wrong)}/cancel", ['reason' => 'Tévesen küldött'], $wrong, 'CANCELLED'],
            ["/api/notices/{$w->noticeOf($manual)}/cancel", ['reason' => 'Téves felvétel'], $manual, 'CANCELLED'],
        ] as [$url, $body, $id, $status]) {
            $request = Call::newRequestId()->value;
            $answer = Browser::data($write($b, $url, $body, $request));
            Assert::same([['id' => $w->noticeOf($id), 'status' => $status]], $answer['notices'], $url);
            Assert::same($answer, Browser::data($write($b, $url, $body, $request)), $url);
            Assert::same($status, $w->noticeStatus($w->noticeOf($id)));
        }
        Browser::error($write($b, "/api/notices/{$w->noticeOf($package)}/cancel", ['reason' => 'Téves']), 409, 'NOTICE_HAS_RECEIPTS');
    });

    // ---------------------------------------------------------------- Átvétel javítása

    $suite->integration('AC-149 Átvétel javítása: könyvelés, ha a különbség szabad; egyébként leltárkérés, mozgás nélkül', static function (World $w) use ($login, $page, $write): void {
        $owner = $w->owner('T1');
        $item = $w->stocked($owner, 'P-1', 'A', 1);
        $package = $w->package($owner, [[$item, 100]]);
        $first = $w->do('warehouse_worker', 'receive', $package, 'P-1', 'A', 100)->receiptId;
        $w->run($w->reserveCall($owner, $item, 96));
        $b = $login($w, 'warehouse_manager');
        $url = "/api/receipts/{$first}/correct";
        $before = $w->snapshot();
        foreach ([['quantity' => 100], ['quantity' => 101], ['quantity' => -1], ['quantity' => '90'], ['reason' => ''], ['reason' => null], ['count_location' => 5]] as $changes) {
            Browser::error($write($b, $url, $changes + ['quantity' => 90, 'reason' => 'Elszámolás']), 422, 'INVALID_INPUT');
        }
        $w->assertUnchanged($before, 'Az elutasított javítás változást hagyott');

        $stock = static fn (): array => [$w->rows('SELECT * FROM stock ORDER BY id'), $w->count('stock_movements')];
        $unchanged = $stock();
        $id = Call::newRequestId()->value;
        $answer = Browser::data($write($b, $url, ['quantity' => 90, 'reason' => 'Elszámolás'], $id));
        Assert::true($answer['count_request_id'] !== null && $answer['operation_id'] === null, 'Nem leltárkérés készült.');
        Assert::same($unchanged, $stock());
        Assert::same($answer, Browser::data($write($b, $url, ['quantity' => 90, 'reason' => 'Elszámolás'], $id)));
        Assert::same(1, $w->count('count_requests'));
        Browser::error($write($b, $url, ['quantity' => 80, 'reason' => 'Újra']), 409, 'RECEIPT_NOT_VALID');
        Assert::same([['COUNT_REQUESTED', 90]], array_map(
            static fn (array $r): array => [$r['status'], $r['reported_quantity']],
            $page($b, "/inbound/packages/{$package}")['receipts'],
        ));

        $second = $w->do('warehouse_worker', 'receive', $w->package($owner, [[$item, 8]]), 'P-1', 'A', 8)->receiptId;
        $answer = Browser::data($write($b, "/api/receipts/{$second}/correct", ['quantity' => 5, 'reason' => 'Elszámolás'], $id = Call::newRequestId()->value));
        Assert::same([5, null], [$answer['quantity'], $answer['count_request_id']]);
        $after = $stock();
        Assert::same($answer, Browser::data($write($b, "/api/receipts/{$second}/correct", ['quantity' => 5, 'reason' => 'Elszámolás'], $id)));
        Assert::same($after, $stock());
        Browser::data($write($b, "/api/receipts/{$answer['receipt_id']}/correct", ['quantity' => 0, 'reason' => 'Mégsem jött']));
        Assert::same(101, $w->stock($item, 'A')[0]);
    });

    $suite->integration('Sérült áru javítása: a leltározandó helyet elkéri, majd megadva leltárkérés készül', static function (World $w) use ($login, $write): void {
        $owner = $w->owner('T1');
        $w->location('Z', 'BLOCKED');
        $w->location('N', 'NEW_PART');
        $package = $w->package($owner, [[$w->item($owner, 'P-1'), 10]]);
        $receipt = $w->do('warehouse_worker', 'receive', $package, 'P-1', 'Z', 10, StockStatus::Damaged)->receiptId;
        // A feloldásra lefoglalt áru miatt a különbség nincs meg szabadon.
        $w->do('trouble_shooter', 'startUnblock', 'Z', 'P-1', StockStatus::Damaged, 10, 'N');
        $b = $login($w, 'trouble_shooter');
        $body = ['quantity' => 3, 'reason' => 'Elszámolás'];
        Browser::error($write($b, "/api/receipts/{$receipt}/correct", $body), 409, 'COUNT_LOCATION_REQUIRED');
        Browser::error($write($b, "/api/receipts/{$receipt}/correct", $body + ['count_location' => 'NINCS']), 404, 'LOCATION_NOT_FOUND');
        $answer = Browser::data($write($b, "/api/receipts/{$receipt}/correct", $body + ['count_location' => 'Z']));
        Assert::true($answer['count_request_id'] !== null, 'Nem készült leltárkérés.');
    });
};
