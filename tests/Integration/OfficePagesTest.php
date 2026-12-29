<?php

declare(strict_types=1);

use Tests\Support\Assert;
use Tests\Support\Browser;
use Tests\Support\Inbox;
use Tests\Support\Suite;
use Tests\Support\WebApp;
use Tests\Support\World;

/**
 * Az irodai beérkeztetés lapjai a valódi sablonokkal (spec-04, I1, I2, I4, I6). A sablonoknak átadott adatot az
 * OfficeInboundTest vizsgálja. Minden adat kitalált.
 */
return static function (Suite $suite): void {
    $login = static function (World $w, string $role, int ...$owners): Browser {
        $name = 'iroda.' . ($w->count('users') + 1);
        $w->web()->account($name, [$role], $owners);

        return $w->web()->loggedIn($name);
    };
    $html = static fn (Browser $b, string $url): string => WebApp::checkedPage($b->get($url));
    /** A lap műveletgombjai. @return list<string> */
    $actions = static function (Browser $b, string $url) use ($html): array {
        preg_match_all('/data-action="([^"]+)"/', $html($b, $url), $found);

        return $found[1];
    };
    /** A lap cikkfelvételi hivatkozásai. @return list<string> */
    $itemLinks = static function (Browser $b, string $url) use ($html): array {
        preg_match_all('~href="(/items/new\?[^"]*)"~', $html($b, $url), $found);

        return array_map(html_entity_decode(...), $found[1]);
    };
    /** T1 és T2 közös szállítmánya (500001). @return array{int, int, int, int} T1, T2, szállítmány, fájl */
    $shared = static function (World $w): array {
        [$t1, $t2] = $w->inbox()->example();
        $w->inbox()->put('minta.csv', Inbox::fixture('colli_list_two_shipments'));
        Assert::same(1, $w->inbox()->run()->processed);

        return [$t1, $t2, $w->column("SELECT id FROM inbound_shipments WHERE shipment_number = '500001'")[0], $w->inbox()->file()['id']];
    };
    /** T1 és T2 egy-egy ismeretlen cikke egy hibás fájlban. @return array{int, int, int} T1, T2, fájl */
    $failedFile = static function (World $w): array {
        [$t1, $t2] = $w->inbox()->example();
        $w->inbox()->put('hibas.csv', Inbox::fixture('colli_list_two_shipments', [';9001;DEMO100' => ';9001;UJ-9', ';8001;DEMO100' => ';8001;UJ-8']));
        Assert::same(1, $w->inbox()->run()->failed);

        return [$t1, $t2, $w->inbox()->file()['id']];
    };

    $suite->integration('AC-113 HTML-t tartalmazó adat az irodai beérkeztetés minden lapján szöveg marad', static function (World $w) use ($login, $html, $shared): void {
        $evil = static fn (string $name): string => "\"><script>{$name}</script><img src=x>";
        $shows = static function (Browser $b, string $url, string ...$names) use ($html): void {
            // A cikkszám mezőjében a szöveg nagybetűs.
            $body = strtolower(WebApp::withoutModule($html($b, $url)));
            foreach (['<script', '<img'] as $tag) {
                Assert::notContains($tag, $body, $url);
            }
            foreach ($names as $name) {
                Assert::contains("&quot;&gt;&lt;script&gt;{$name}&lt;/script&gt;", $body, "{$url}: {$name}");
            }
        };
        [$t1, , $shipment, $file] = $shared($w);
        $package = $w->column("SELECT id FROM inbound_packages WHERE package_number = '70001'")[0];
        $w->sql('UPDATE owners SET name = ? WHERE id = ?', [$evil('tulajdonos'), $t1]);
        $w->sql('UPDATE items SET name = ?', [$evil('cikknev')]);
        $w->sql('UPDATE inbound_shipments SET carrier_name = ?', [$evil('fuvarozo')]);
        $w->sql('UPDATE inbound_packages SET package_type = ?', [$evil('kollitipus')]);
        $w->sql('UPDATE inbound_files SET original_name = ?', [$evil('fajlnev')]);
        $w->location('N', 'NEW_PART');
        $w->arrive($shipment, '70001');
        $b = $login($w, 'warehouse_manager');
        $shows($b, '/inbound/pending', 'tulajdonos', 'cikknev');

        $receipt = $w->do('warehouse_worker', 'receive', $package, 'DEMO100', 'N', 3)->receiptId;
        $w->do('trouble_shooter', 'correctReceipt', $receipt, 2, $evil('javitas'));
        $notice = $w->noticeOf($package);
        $goods = $w->do('warehouse_worker', 'reportUnknownGoods', $notice, $evil('aruleiras'), 2)->unknownGoodsId;
        $shows($b, "/inbound/packages/{$package}", 'tulajdonos', 'cikknev', 'kollitipus', 'javitas');
        // Nyitott jelzésnél a leírás a gomb attribútumában is szerepel.
        $shows($b, "/inbound/shipments/{$shipment}", 'tulajdonos', 'fuvarozo', 'aruleiras', 'cikknev', 'kollitipus');
        $w->finishShipment($shipment);
        $w->do('trouble_shooter', 'resolveUnknownGoods', $goods, $evil('jelzeszaras'));
        $w->do('trouble_shooter', 'closeDiscrepancy', $notice, $evil('megjegyzes'));
        $shows($b, "/inbound/shipments/{$shipment}", 'megjegyzes', 'jelzeszaras', 'aruleiras');
        $shows($b, '/inbound', 'tulajdonos', 'fuvarozo');
        $shows($b, '/inbound/files', 'tulajdonos', 'fajlnev');
        $shows($b, "/inbound/files/{$file}", 'tulajdonos', 'fajlnev');
        $shows($login($w, 'purchasing_manager'), '/items/new', 'tulajdonos');

        // Hibás fájl: a kapott érték, az üzenet és az elvetés indoka.
        $w->inbox()->put('masik.csv', Inbox::fixture('colli_list_two_shipments', ['DEMO100' => 'UJ-1', '50000' => '60000']));
        Assert::same(1, $w->inbox()->run()->failed);
        $failed = $w->inbox()->file()['id'];
        $w->sql('UPDATE inbound_files SET original_name = ? WHERE id = ?', [$evil('fajlnev'), $failed]);
        $w->sql('UPDATE inbound_file_errors SET received_value = ?, message = ?', [$evil('ertek'), $evil('uzenet')]);
        $shows($login($w, 'admin'), "/inbound/files/{$failed}", 'fajlnev', 'ertek', 'uzenet');
        // A kapott érték a cikkfelvétel hivatkozásán át az űrlap mezőjébe is eljut.
        $buyer = $login($w, 'purchaser', $t1);
        $shows($buyer, "/inbound/files/{$failed}", 'ertek');
        $shows($buyer, '/items/new?item_number=' . rawurlencode($evil('ertek')), 'ertek');
        $w->services->inbound->files->reject($w->actor('admin'), $failed, $evil('indok'));
        $shows($b, "/inbound/files/{$failed}", 'fajlnev', 'indok', 'ertek');
    });

    $suite->integration('AC-177 Szállítmány és kolli: csak az állapotban elvégezhető műveletek gombjai, jog nélkül egyik sem', static function (World $w) use ($login, $actions): void {
        [$owner] = $w->inbox()->example();
        $file = $w->inbox()->received('x');
        $w->location('N', 'NEW_PART');
        $item = $w->item($owner, 'P-1');
        $package = static fn (bool $arrived = true): int => $w->package($owner, [[$item, 5]], $arrived);
        $goods = static fn (int $id): int => $w->do('warehouse_worker', 'reportUnknownGoods', $w->noticeOf($id), 'Doboz', 1)->unknownGoodsId;
        $receive = static fn (int $id): mixed => $w->do('warehouse_worker', 'receive', $id, 'P-1', 'N', 2);
        $case = [
            'várt' => $package(false), 'folyamatban, üres' => $package(), 'folyamatban, betárolt áruval' => $package(),
            'folyamatban, nyitott jelzéssel' => $package(), 'folyamatban, kollilistából' => $package(), 'eltérés' => $package(),
            'eltérés, nyitott jelzéssel' => $package(), 'lezárt' => $package(), 'visszavont' => $package(false),
        ];
        foreach (['folyamatban, betárolt áruval', 'eltérés', 'lezárt'] as $name) {
            $receive($case[$name]);
        }
        foreach (['folyamatban, nyitott jelzéssel', 'eltérés, nyitott jelzéssel'] as $name) {
            $goods($case[$name]);
        }
        $w->sql("UPDATE inbound_shipments SET source = 'FILE', created_by = NULL, inbound_file_id = ?, carrier_name = 'Minta', vehicle_plate = 'ABC-1',
            departed_on = '2026-12-27' WHERE id = ?", [$file, $w->shipmentOf($case['folyamatban, kollilistából'])]);
        $resolved = $goods($case['lezárt']);
        $w->do('trouble_shooter', 'resolveUnknownGoods', $resolved, 'Visszavitték');
        foreach (['eltérés', 'eltérés, nyitott jelzéssel', 'lezárt'] as $name) {
            $w->finishShipment($w->shipmentOf($case[$name]));
        }
        $w->do('trouble_shooter', 'closeDiscrepancy', $w->noticeOf($case['lezárt']), 'Rendben');
        $w->do('trouble_shooter', 'cancelShipment', $w->shipmentOf($case['visszavont']), 'Téves');

        // Állapotonként a szállítmány, majd a kolli lapjának gombjai, az oldal sorrendjében.
        $expected = [
            'várt' => [['shipment-not-arrived', 'shipment-cancel', 'package-add'], ['line-add']],
            'folyamatban, üres' => [['notice-cancel', 'package-add'], ['line-add']],
            'folyamatban, betárolt áruval' => [['package-add'], ['line-add', 'receipt-correct']],
            'folyamatban, nyitott jelzéssel' => [['goods-resolve', 'package-add'], ['line-add']],
            'folyamatban, kollilistából' => [['package-add'], ['line-add']],
            'eltérés' => [['notice-close', 'notice-reopen'], ['receipt-correct']],
            'eltérés, nyitott jelzéssel' => [['goods-resolve', 'notice-reopen'], []],
            'lezárt' => [[], []],
            'visszavont' => [[], []],
        ];
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $b = $login($w, $role, $owner);
            $canAct = in_array($role, ['trouble_shooter', 'warehouse_manager'], true);
            foreach ($expected as $name => $buttons) {
                Assert::same($canAct ? $buttons : [[], []], [
                    $actions($b, "/inbound/shipments/{$w->shipmentOf($case[$name])}"), $actions($b, "/inbound/packages/{$case[$name]}"),
                ], "{$role}: {$name}");
            }
        }
    });

    $suite->integration('AC-146 Importfájl: újraindítás és elvetés gombja csak hibás fájlnál, interface.manage joggal', static function (World $w) use ($login, $actions, $html, $failedFile): void {
        [$t1, , $file] = $failedFile($w);
        $url = "/inbound/files/{$file}";
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $b = $login($w, $role, $t1);
            Assert::same($role === 'admin' ? ['file-restart', 'file-reject'] : [], $actions($b, $url), $role);
        }
        $b = $login($w, 'admin');
        $files = $w->services->inbound->files;
        $files->restart($w->actor('admin'), $file);
        Assert::same([], $actions($b, $url), 'RECEIVED');
        Assert::contains('A fájl a következő ütemezett futáskor kerül sorra.', $html($b, $url));
        $w->inbox()->run();
        Assert::same(['file-restart', 'file-reject'], $actions($b, $url), 'Ismét FAILED');
        $files->reject($w->actor('admin'), $file, 'Rossz fájl');
        Assert::same([], $actions($b, $url), 'REJECTED');
        Assert::contains('Rossz fájl', $html($b, $url));
        $w->inbox()->put('jo.csv', Inbox::fixture());
        Assert::same(1, $w->inbox()->run()->processed);
        Assert::same([], $actions($b, "/inbound/files/{$w->inbox()->file()['id']}"), 'PROCESSED');
    });

    $suite->integration('AC-178 A kolli lapjának forrásában érték és pénznem csak inbound.view_value joggal van', static function (World $w) use ($login, $html): void {
        $owner = $w->owner('T1');
        $package = $w->package($owner, [[$w->item($owner, 'P-1'), 5]]);
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $body = $html($login($w, $role, $owner), "/inbound/packages/{$package}");
            $canSee = in_array($role, ['admin', 'purchaser', 'purchasing_manager'], true);
            foreach (['12,50', 'EUR', '>Érték</th>'] as $text) {
                Assert::same($canSee, str_contains($body, $text), "{$role}: {$text}");
            }
            $canSee || Assert::true(preg_match('/12[.,]50?|value_|érték/iu', $body) === 0, "{$role}: az értékre utaló szöveg");
        }
    });

    $suite->integration('AC-147 Korlátozott néző a megjegyzést és az indokot nem kapja meg, és a lap a hiányukat sem állítja', static function (World $w) use ($login, $html, $shared): void {
        [, $t2, $shipment, $file] = $shared($w);
        $own = $w->column('SELECT id FROM inbound_packages WHERE owner_id = ?', [$t2])[0];
        $w->arrive($shipment, '70002');
        $goods = $w->do('warehouse_worker', 'reportUnknownGoods', $w->noticeOf($own), 'Doboz', 1)->unknownGoodsId;
        $w->do('trouble_shooter', 'resolveUnknownGoods', $goods, 'Titkos jelzés');
        $w->finishShipment($shipment);
        $w->do('trouble_shooter', 'closeDiscrepancy', $w->noticeOf($own), 'Titkos megjegyzés');
        $w->sql("UPDATE inbound_files SET status = 'REJECTED', rejection_reason = 'Titkos indok', rejected_by = ? WHERE id = ?", [$w->userId(), $file]);
        $pages = [
            "/inbound/shipments/{$shipment}" => ['Lezárva', 'Titkos megjegyzés', 'Titkos jelzés'],
            "/inbound/files/{$file}" => ['Elvetve', 'Titkos indok'],
        ];
        $all = $login($w, 'auditor');
        foreach (['owner_user', 'purchaser'] as $role) {
            $b = $login($w, $role, $t2);
            foreach ($pages as $url => [$status, $first]) {
                $body = $html($b, $url);
                Assert::contains($status, $body, "{$role}: {$url}");
                foreach (['Titkos', '70001', 'T1 Kital'] as $hidden) {
                    Assert::notContains($hidden, $body, "{$role}: {$url}");
                }
                Assert::true(preg_match('/megjegyzés|indok/iu', $body) === 0, "{$role}: {$url} a rejtett szövegre utal.");
            }
        }
        foreach ($pages as $url => $texts) {
            foreach ($texts as $text) {
                Assert::contains($text, $html($all, $url), $url);
            }
        }
    });

    $suite->integration('AC-176 „Cikk felvétele” csak a legutóbbi próbálkozás sorában, a tulajdonos cikkeinek kezelőjénél', static function (World $w) use ($login, $html, $itemLinks, $failedFile): void {
        [$t1, $t2, $file] = $failedFile($w);
        $url = "/inbound/files/{$file}";
        $link = static fn (int $owner, string $number): string => "/items/new?owner_id={$owner}&item_number={$number}&file_id={$file}";
        $expected = [
            'purchaser' => [$link($t1, 'UJ-9')], 'purchasing_manager' => [$link($t1, 'UJ-9'), $link($t2, 'UJ-8')],
            'admin' => [$link($t1, 'UJ-9'), $link($t2, 'UJ-8')],
        ];
        $browsers = [];
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $browsers[$role] = $login($w, $role, $t1);
            Assert::same($expected[$role] ?? [], $itemLinks($browsers[$role], $url), $role);
        }
        // A hivatkozás a kitöltött űrlapra visz.
        $form = $html($browsers['purchaser'], $expected['purchaser'][0]);
        Assert::contains("<option value=\"{$t1}\" selected>", $form);
        Assert::contains('value="UJ-9"', $form);
        Assert::contains("href=\"{$url}\"", $form);

        $files = $w->services->inbound->files;
        $files->restart($w->actor('admin'), $file);
        Assert::same($expected['purchaser'], $itemLinks($browsers['purchaser'], $url), 'Újraindítva');
        $w->inbox()->run();
        Assert::same(4, $w->count('inbound_file_errors', "code = 'ITEM_UNKNOWN'"), 'Két próbálkozás hibasorai');
        foreach (['purchaser', 'admin'] as $role) {
            Assert::same($expected[$role], $itemLinks($browsers[$role], $url), "{$role}: a második próbálkozás után");
        }
        // A csak régi próbálkozást mutató lapon sincs hivatkozás.
        Assert::same([], $itemLinks($browsers['purchaser'], "{$url}?size=1&page=2"));
        $files->reject($w->actor('admin'), $file, 'Rossz fájl');
        Assert::same([], $itemLinks($browsers['admin'], $url), 'Elvetve');
    });
};
