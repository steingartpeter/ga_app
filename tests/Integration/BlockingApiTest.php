<?php

declare(strict_types=1);

use App\Core\Response;
use App\Core\Route;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use App\Domain\User\Permission;
use Tests\Support\Assert;
use Tests\Support\Browser;
use Tests\Support\Call;
use Tests\Support\Suite;
use Tests\Support\World;

/**
 * A zárolás és a feloldás végpontjai a teljes webalkalmazáson át (spec-04, M10; docs/api.md, „Zárolás és feloldás”).
 * Minden adat kitalált. A készlet és a mozgások egyezését minden teszt végén a World::assertInvariants() ellenőrzi.
 */
return static function (Suite $suite): void {
    $login = static function (World $w, string $role, int ...$owners): Browser {
        $w->web()->account("u.{$role}", [$role], $owners);

        return $w->web()->loggedIn("u.{$role}", 'mobile');
    };
    /** Írás új vagy megadott kérésazonosítóval. */
    $write = static fn (Browser $b, string $url, array $body = [], ?string $id = null): Response
        => $b->post($url, ['request_id' => $id ?? Call::newRequestId()->value] + $body);
    $block = static fn (int $quantity, array $changes = []): array => $changes + [
        'source' => 'A', 'item_code' => 'P-1', 'source_status' => 'AVAILABLE', 'quantity' => $quantity, 'target' => 'Z', 'target_status' => 'DAMAGED',
    ];
    $unblock = static fn (int $quantity, array $changes = []): array => $changes + [
        'source' => 'Z', 'item_code' => 'P-1', 'source_status' => 'DAMAGED', 'quantity' => $quantity,
    ];
    $target = static fn (Browser $b, string $source, string $code = 'P-1'): array
        => Browser::data($b->get('/api/blocks/target?' . http_build_query(['source' => $source, 'code' => $code])));
    /** Az olvasott akadály és az írás hibája kódban, szövegben és részletekben azonos. */
    $sameError = static function (?array $obstacle, Response $response): void {
        $obstacle === null
            ? Browser::data($response)
            : Assert::same($obstacle, Browser::error($response, 409, $obstacle['code']) + ['details' => []]);
    };
    /** Az example() és a Z helyen 3 sérült, 2 visszatartott darab. @return array{int, int} tulajdonos, cikk */
    $withBlocked = static function (World $w): array {
        [$owner, $item] = $w->example();
        foreach ([[3, StockStatus::Damaged], [2, StockStatus::OnHold]] as [$quantity, $status]) {
            $task = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, $quantity, 'Z', $status)->taskId;
            $w->do('warehouse_worker', 'confirmBlock', $task, 'Z');
        }

        return [$owner, $item];
    };
    /** Standard hely nélküli cikk 5 sérült darabja a Z helyen; az N üres új cikk hely. @return array{int, int} tulajdonos, cikk */
    $unassigned = static function (World $w): array {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('A');
        $w->location('N', 'NEW_PART');
        $w->location('Z', 'BLOCKED');
        $w->receive($owner, $item, 'Z', 5, StockStatus::Damaged);

        return [$owner, $item];
    };
    /** E szakasz végpontjai. @return list<Route> */
    $routes = static fn (World $w): array => array_values(array_filter(
        $w->web()->http->router->routes(),
        static fn (Route $r): bool => preg_match('~\A/api/(blocks|unblocks)(/|\z)~', $r->pattern) === 1,
    ));

    $suite->integration('AC-125, AC-168 Zárolás: az indítás csak foglal, a feladat a listán áll, a zárolt hely beolvasása egy BLOCK mozgást könyvel', static function (World $w) use ($login, $write, $block, $target): void {
        [$owner, $item] = $w->example();
        $b = $login($w, 'trouble_shooter');
        $shown = $target($b, 'A', 'p-1');
        $keys = array_keys($shown);
        sort($keys);
        Assert::same(['item_id', 'item_name', 'item_number', 'item_status', 'locations', 'obstacle', 'owner_id', 'owner_name', 'source', 'stock', 'target', 'type'], $keys);
        Assert::same(['BLOCK', 'A', null, ['Z'], null, $item], [$shown['type'], $shown['source'], $shown['target'], $shown['locations'], $shown['obstacle'], $shown['item_id']]);
        Assert::same([['stock_status' => 'AVAILABLE', 'quantity' => 40, 'reserved_quantity' => 30, 'free_quantity' => 10]], $shown['stock']);

        $movements = $w->count('stock_movements');
        $id = Call::newRequestId()->value;
        $started = Browser::data($write($b, '/api/blocks', $block(5), $id));
        Assert::same($started, Browser::data($write($b, '/api/blocks', $block(5), $id)), 'Ismételt kérés');
        Browser::error($write($b, '/api/blocks', $block(4), $id), 409, 'REQUEST_ID_REUSED');
        Assert::same([$movements, 1, [40, 35], 'PENDING'], [$w->count('stock_movements'), $w->count('transfer_tasks'), $w->stock($item, 'A'), $started['task_status']]);
        Assert::same(5, $target($b, 'A')['stock'][0]['free_quantity']);
        Assert::same(['free' => 5], array_intersect_key(Browser::error($write($b, '/api/blocks', $block(6)), 409, 'INSUFFICIENT_STOCK')['details'], ['free' => 1]));

        [$task] = Browser::data($b->get('/api/blocks'))['tasks'];
        Assert::true(preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $task['created_at']) === 1, $task['created_at']);
        $expected = [
            'id' => $started['task_id'], 'type' => 'BLOCK', 'status' => 'PENDING', 'item_id' => $item, 'item_number' => 'P-1',
            'item_name' => 'Próbacikk', 'item_status' => 'ACTIVE', 'owner_id' => $owner, 'owner_name' => 'T1 Kitalált Kft.', 'quantity' => 5,
            'source' => 'A', 'target' => 'Z', 'source_status' => 'AVAILABLE', 'target_status' => 'DAMAGED',
            'started_by' => 'u.trouble_shooter neve', 'created_at' => $task['created_at'],
        ];
        Assert::same($expected, $task);
        $url = "/api/blocks/{$task['id']}";
        Assert::same($expected + ['obstacle' => null], Browser::data($b->get($url)));

        $id = Call::newRequestId()->value;
        $done = Browser::data($write($b, "{$url}/confirm", ['target' => 'Z'], $id));
        Assert::same($done, Browser::data($write($b, "{$url}/confirm", ['target' => 'Z'], $id)), 'Ismételt kérés');
        Assert::same([[35, 30], [5, 0]], [$w->stock($item, 'A'), $w->stock($item, 'Z', 'DAMAGED')]);
        Assert::same([['A', 'AVAILABLE', -5], ['Z', 'DAMAGED', 5]], $w->movements($done['operation_id']));
        Assert::same(1, $w->count('stock_operations', "movement_type = 'BLOCK'"));
        Assert::same([], Browser::data($b->get('/api/blocks'))['tasks']);
        Assert::same(['COMPLETED', null], array_values(array_intersect_key(Browser::data($b->get($url)), ['status' => 1, 'obstacle' => 1])));
        foreach (['confirm', 'cancel'] as $action) {
            Browser::error($write($b, "{$url}/{$action}", ['target' => 'Z']), 409, 'TASK_CLOSED');
        }
    });

    $suite->integration('AC-169, AC-175 Feloldás: állapotonként a szabad darab, a cél a standard hely; a többi állapot a helyén marad', static function (World $w) use ($login, $write, $unblock, $target, $withBlocked): void {
        [, $item] = $withBlocked($w);
        $b = $login($w, 'warehouse_manager');
        $shown = $target($b, 'Z');
        Assert::same(['UNBLOCK', 'A', [], null], [$shown['type'], $shown['target'], $shown['locations'], $shown['obstacle']]);
        $free = array_column($shown['stock'], 'free_quantity', 'stock_status');
        ksort($free);
        Assert::same(['DAMAGED' => 3, 'ON_HOLD' => 2], $free);
        $before = $w->snapshot();
        Browser::error($write($b, '/api/unblocks', $unblock(3, ['source_status' => 'ON_HOLD'])), 409, 'INSUFFICIENT_STOCK');
        Browser::error($write($b, '/api/unblocks', $unblock(1, ['source_status' => 'AVAILABLE'])), 409, 'INSUFFICIENT_STOCK');
        Browser::error($write($b, '/api/unblocks', $unblock(1, ['target' => 'B'])), 409, 'WRONG_LOCATION');
        $w->assertUnchanged($before, 'Az elutasított feloldás változást hagyott');

        $task = Browser::data($write($b, '/api/unblocks', $unblock(2, ['source_status' => 'ON_HOLD'])))['task_id'];
        $shown = Browser::data($b->get("/api/blocks/{$task}"));
        Assert::same(['UNBLOCK', 'Z', 'A', 'ON_HOLD', 'AVAILABLE', null], array_map(static fn (string $key): mixed => $shown[$key], ['type', 'source', 'target', 'source_status', 'target_status', 'obstacle']));
        $done = Browser::data($write($b, "/api/unblocks/{$task}/confirm", ['target' => 'A']));
        Assert::same([['Z', 'ON_HOLD', -2], ['A', 'AVAILABLE', 2]], $w->movements($done['operation_id']));
        Assert::same([[37, 30], [3, 0], null], [$w->stock($item, 'A'), $w->stock($item, 'Z', 'DAMAGED'), $w->stock($item, 'Z', 'ON_HOLD')]);
        Assert::same(1, $w->count('stock_operations', "movement_type = 'UNBLOCK'"));
        // A feloldott darabok eladhatók.
        $w->run($w->reserveCall($w->ownerId('T1'), $item, 7));
    });

    $suite->integration('AC-170 Hibás állapot és hiányzó mező 422, a mező megnevezésével, változás nélkül', static function (World $w) use ($login, $write, $block, $unblock, $routes): void {
        $w->example();
        $b = $login($w, 'trouble_shooter');
        $before = $w->snapshot();
        foreach (['target_status' => ['AVAILABLE', 'X', '', null, 5], 'source_status' => ['X', null], 'quantity' => ['5', null], 'target' => [null], 'source' => [null], 'item_code' => [7]] as $field => $values) {
            foreach ($values as $value) {
                Assert::same($field, Browser::error($write($b, '/api/blocks', $block(5, [$field => $value])), 422, 'INVALID_INPUT')['details']['field'], $field);
            }
        }
        foreach ([0, -1] as $quantity) {
            Browser::error($write($b, '/api/blocks', $block($quantity)), 422, 'INVALID_INPUT');
        }
        Assert::same('source_status', Browser::error($write($b, '/api/unblocks', $unblock(1, ['source_status' => 'X'])), 422, 'INVALID_INPUT')['details']['field']);
        $checked = 0;
        foreach ($routes($w) as $route) {
            if ($route->method !== 'POST') {
                continue;
            }
            foreach ([[], ['request_id' => 'nem-uuid']] as $id) {
                $error = Browser::error($b->post(str_replace('{id}', '1', $route->pattern), $id + $block(5)), 422, 'INVALID_INPUT');
                Assert::same('request_id', $error['details']['field'], $route->pattern);
            }
            $checked++;
        }
        Assert::same(5, $checked, 'Írások száma');
        foreach (['source=A' => 'code', 'code=P-1' => 'source'] as $query => $field) {
            Assert::same($field, Browser::error($b->get("/api/blocks/target?{$query}"), 422, 'INVALID_INPUT')['details']['field']);
        }
        $w->assertUnchanged($before, 'A hibás kérés változást hagyott');
    });

    $suite->integration('AC-171 Raktári dolgozó nem indíthat és nem mondhat le, de mindkét feladatot igazolhatja', static function (World $w) use ($login, $write, $block, $unblock, $withBlocked): void {
        [, $item] = $withBlocked($w);
        $shooter = $login($w, 'trouble_shooter');
        $worker = $login($w, 'warehouse_worker');
        $blocking = Browser::data($write($shooter, '/api/blocks', $block(2)))['task_id'];
        $unblocking = Browser::data($write($shooter, '/api/unblocks', $unblock(1)))['task_id'];
        $before = $w->snapshot();
        Browser::error($write($worker, '/api/blocks', $block(1)), 403, 'FORBIDDEN');
        Browser::error($write($worker, '/api/unblocks', $unblock(1)), 403, 'FORBIDDEN');
        Browser::error($write($worker, "/api/blocks/{$blocking}/cancel"), 403, 'FORBIDDEN');
        Browser::error($worker->get('/api/blocks/target?source=A&code=P-1'), 403, 'FORBIDDEN');
        $w->assertUnchanged($before, 'A tiltott kérés változást hagyott');
        Assert::same([$blocking, $unblocking], array_column(Browser::data($worker->get('/api/blocks'))['tasks'], 'id'), 'A legrégebbi elöl.');
        Browser::data($write($worker, "/api/blocks/{$blocking}/confirm", ['target' => 'Z']));
        Browser::data($write($worker, "/api/unblocks/{$unblocking}/confirm", ['target' => 'A']));
        Assert::same([[34, 30], [4, 0]], [$w->stock($item, 'A'), $w->stock($item, 'Z', 'DAMAGED')]);
    });

    $suite->integration('AC-171 Minden végpont és oldal joga a szerződés szerinti; jog nélkül 403, változás nélkül', static function (World $w) use ($login, $block, $routes): void {
        [$owner] = $w->example();
        $any = [Permission::TransferConfirm, Permission::StockBlock];
        $start = [Permission::StockBlock];
        $expected = [
            'GET /api/blocks' => $any, 'GET /api/blocks/target' => $start, 'GET /api/blocks/{id}' => $any,
            'POST /api/blocks' => $start, 'POST /api/unblocks' => $start, 'POST /api/blocks/{id}/confirm' => $any,
            'POST /api/unblocks/{id}/confirm' => $any, 'POST /api/blocks/{id}/cancel' => $start,
            'GET /m/blocks' => $any, 'GET /m/blocks/new' => $start, 'GET /m/blocks/{id}' => $any,
        ];
        $pages = array_filter($w->web()->http->router->routes(), static fn (Route $r): bool => str_starts_with($r->pattern, '/m/blocks'));
        $checked = [...$routes($w), ...array_values($pages)];
        $found = [];
        foreach ($checked as $route) {
            $found["{$route->method} {$route->pattern}"] = $route->access->permissions;
        }
        ksort($expected);
        ksort($found);
        Assert::same($expected, $found);
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $actor = $w->actorOf($role, $owner);
            $b = $login($w, $role, $owner);
            $before = $w->snapshot();
            foreach ($checked as $route) {
                if ($actor->canAny(...$route->access->permissions)) {
                    continue;
                }
                $url = str_replace('{id}', '1', $route->pattern);
                $response = $route->method === 'GET' ? $b->get($url) : $b->post($url, ['request_id' => Call::newRequestId()->value] + $block(1));
                Assert::same(403, $response->status, "{$role}: {$route->method} {$route->pattern}");
            }
            $reads = $actor->canAny(Permission::PutawayConfirm, Permission::PutawayResolve, Permission::TransferStart, Permission::StockBlock);
            Assert::same($reads ? 200 : 403, $b->get('/api/stock/location?barcode=A')->status, $role);
            $w->assertUnchanged($before, "{$role}: a tiltott kérés változást hagyott");
        }
    });

    $suite->integration('A hely tartalma egyedül a stock.block joggal is olvasható', static function (World $w) use ($login): void {
        $w->example();
        $where = "role_id = (SELECT id FROM roles WHERE code = 'trouble_shooter')
            AND permission_id IN (SELECT id FROM permissions WHERE code IN ('putaway.confirm', 'putaway.resolve', 'transfer.start'))";
        $removed = $w->rows("SELECT role_id, permission_id FROM role_permissions WHERE {$where}");
        $w->sql("DELETE FROM role_permissions WHERE {$where}");
        try {
            $b = $login($w, 'trouble_shooter');
            Browser::error($b->get('/api/putaway/target?source=A&code=P-1'), 403, 'FORBIDDEN');
            Assert::same('STORAGE', Browser::data($b->get('/api/stock/location?barcode=A'))['type']);
        } finally {
            foreach ($removed as $row) {
                $w->sql('INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)', array_values($row));
            }
        }
    });

    $suite->integration('AC-172 Nem a kiírt célhely: nincs mozgás, a válasz a várt helyet nevezi meg', static function (World $w) use ($login, $write, $block, $unblock, $withBlocked): void {
        $withBlocked($w);
        $w->location('Z2', 'BLOCKED');
        $b = $login($w, 'trouble_shooter');
        $blocking = Browser::data($write($b, '/api/blocks', $block(2)))['task_id'];
        $unblocking = Browser::data($write($b, '/api/unblocks', $unblock(1)))['task_id'];
        $before = $w->snapshot();
        foreach ([["/api/blocks/{$blocking}", 'Z', ['Z2', 'A', 'NINCS']], ["/api/unblocks/{$unblocking}", 'A', ['B', 'Z', 'NINCS']]] as [$url, $expected, $codes]) {
            foreach ($codes as $code) {
                Assert::same(['expected_location' => $expected], Browser::error($write($b, "{$url}/confirm", ['target' => $code]), 409, 'WRONG_LOCATION')['details'], $code);
            }
        }
        // A két feladatfajta igazolása nem cserélhető fel.
        Browser::error($write($b, "/api/unblocks/{$blocking}/confirm", ['target' => 'Z']), 409, 'TASK_WRONG_TYPE');
        Browser::error($write($b, "/api/blocks/{$unblocking}/confirm", ['target' => 'A']), 409, 'TASK_WRONG_TYPE');
        $w->assertUnchanged($before, 'Az elutasított igazolás változást hagyott');
    });

    $suite->integration('AC-173 Feloldás új cikk helyre, közben standard helyet kap: az akadály az igazolásé, lemondás után a standard helyre indítható', static function (World $w) use ($login, $write, $unblock, $target, $sameError, $unassigned): void {
        [$owner, $item] = $unassigned($w);
        $b = $login($w, 'trouble_shooter');
        $shown = $target($b, 'Z');
        Assert::same(['UNBLOCK', null, ['N'], null], [$shown['type'], $shown['target'], $shown['locations'], $shown['obstacle']]);
        Browser::error($write($b, '/api/unblocks', $unblock(2)), 409, 'ITEM_HAS_NO_LOCATION');
        Browser::error($write($b, '/api/unblocks', $unblock(2, ['target' => 'A'])), 409, 'LOCATION_WRONG_TYPE');
        $task = Browser::data($write($b, '/api/unblocks', $unblock(2, ['target' => 'N'])))['task_id'];
        $w->atNewPart($owner, $item, 'N2', 4);
        $w->run($w->assignCall('N2', 'P-1', 'A'));

        $obstacle = Browser::data($b->get("/api/blocks/{$task}"))['obstacle'];
        Assert::same(['WRONG_LOCATION', 'A'], [$obstacle['code'], $obstacle['details']['expected_location']]);
        $before = $w->snapshot();
        $sameError($obstacle, $write($b, "/api/unblocks/{$task}/confirm", ['target' => 'N']));
        $w->assertUnchanged($before, 'Az elutasított igazolás változást hagyott');
        Assert::same('CANCELLED', Browser::data($write($b, "/api/blocks/{$task}/cancel"))['task_status']);
        Assert::same(['CANCELLED', null], array_values(array_intersect_key(Browser::data($b->get("/api/blocks/{$task}")), ['status' => 1, 'obstacle' => 1])));

        Assert::same(['A', []], [$target($b, 'Z')['target'], $target($b, 'Z')['locations']]);
        $task = Browser::data($write($b, '/api/unblocks', $unblock(2)))['task_id'];
        Browser::data($write($b, "/api/unblocks/{$task}/confirm", ['target' => 'A']));
        Assert::same([[6, 0], [3, 0]], [$w->stock($item, 'A'), $w->stock($item, 'Z', 'DAMAGED')]);
    });

    $suite->integration('AC-174 Közben érkezett jelzés: az igazolás elutasítva, a lemondás sikeres, a foglalás megszűnik', static function (World $w) use ($login, $write, $block, $sameError): void {
        [, $item] = $w->example();
        $b = $login($w, 'trouble_shooter');
        $task = Browser::data($write($b, '/api/blocks', $block(5)))['task_id'];
        $report = $w->reportNoFit();
        $obstacle = Browser::data($b->get("/api/blocks/{$task}"))['obstacle'];
        Assert::same(['ITEM_HAS_NO_FIT_REPORT', $report], [$obstacle['code'], $obstacle['details']['report_id']]);
        $before = $w->snapshot();
        $sameError($obstacle, $write($b, "/api/blocks/{$task}/confirm", ['target' => 'Z']));
        $w->assertUnchanged($before, 'Az elutasított igazolás változást hagyott');
        $id = Call::newRequestId()->value;
        $result = Browser::data($write($b, "/api/blocks/{$task}/cancel", [], $id));
        Assert::same($result, Browser::data($write($b, "/api/blocks/{$task}/cancel", [], $id)), 'Ismételt kérés');
        Assert::same([[40, 30], 0], [$w->stock($item, 'A'), $w->count('stock_operations', "movement_type = 'BLOCK'")]);
        // Az eladható készlet újra a teljes szabad mennyiség, a jelzés pedig rendezhető.
        Browser::data($write($b, "/api/no-fit-reports/{$report}/resolve", ['target' => 'B']));
    });

    $suite->integration('Közben indított áthelyezés: a zárolás és a feloldás igazolása is ITEM_IN_TRANSFER, az adatlap akadályával azonosan', static function (World $w) use ($login, $write, $block, $unblock, $sameError, $unassigned): void {
        [$owner, $item] = $unassigned($w);
        $w->location('B');
        $w->atNewPart($owner, $item, 'N2', 4);
        $w->atNewPart($owner, $item, 'N3', 6);
        $b = $login($w, 'trouble_shooter');
        // Új cikk helyről, illetve oda tartanak, ezért a standard hely áthelyezését nem akadályozzák.
        $tasks = [
            ['blocks', Browser::data($write($b, '/api/blocks', $block(2, ['source' => 'N2'])))['task_id'], 'Z'],
            ['unblocks', Browser::data($write($b, '/api/unblocks', $unblock(1, ['target' => 'N'])))['task_id'], 'N'],
        ];
        $w->run($w->assignCall('N3', 'P-1', 'A'));
        $transfer = Browser::data($write($b, '/api/transfers', ['item_id' => $item, 'target' => 'B']))['task_id'];
        $before = $w->snapshot();
        foreach ($tasks as [$kind, $task, $code]) {
            $obstacle = Browser::data($b->get("/api/blocks/{$task}"))['obstacle'];
            Assert::same(['ITEM_IN_TRANSFER', $transfer], [$obstacle['code'], $obstacle['details']['task_id']], $kind);
            $sameError($obstacle, $write($b, "/api/{$kind}/{$task}/confirm", ['target' => $code]));
        }
        $w->assertUnchanged($before, 'Az elutasított igazolás változást hagyott');
    });

    $suite->integration('Kifutó, standard hely nélküli cikk nem oldható fel: sem indítás, sem igazolás', static function (World $w) use ($login, $write, $unblock, $target, $sameError, $unassigned): void {
        [, $item] = $unassigned($w);
        $b = $login($w, 'trouble_shooter');
        $task = Browser::data($write($b, '/api/unblocks', $unblock(1, ['target' => 'N'])))['task_id'];
        $w->setItemStatus($item, 'PHASING_OUT');
        $before = $w->snapshot();
        $obstacles = [$target($b, 'Z')['obstacle'], Browser::data($b->get("/api/blocks/{$task}"))['obstacle']];
        Assert::same(['ITEM_STATUS_NOT_ALLOWED', 'ITEM_STATUS_NOT_ALLOWED'], array_column($obstacles, 'code'));
        $sameError($obstacles[0], $write($b, '/api/unblocks', $unblock(1, ['target' => 'N'])));
        $sameError($obstacles[1], $write($b, "/api/unblocks/{$task}/confirm", ['target' => 'N']));
        $w->assertUnchanged($before, 'Az elutasított feloldás változást hagyott');
    });

    // ---------------------------------------------------------------- Akadályok

    $discontinue = static fn (World $w) => $w->sql("UPDATE items SET status = 'DISCONTINUED'");
    foreach ([
        'zárolás, nincs akadály' => ['A', static fn (World $w) => null, null],
        'zárolás, nyitott jelzés' => ['A', static fn (World $w) => $w->reportNoFit(), 'ITEM_HAS_NO_FIT_REPORT'],
        'zárolás, folyó áthelyezés' => ['A', static fn (World $w, int $item) => $w->do('trouble_shooter', 'startTransfer', $item, 'B'), 'ITEM_IN_TRANSFER'],
        'zárolás, leltár a forráshelyen' => ['A', static fn (World $w) => $w->setLocationStatus('A', 'COUNTING'), 'LOCATION_STATUS_NOT_ALLOWED'],
        'zárolás, minden darab foglalt' => ['A', static fn (World $w, int $item) => $w->run($w->reserveCall($w->ownerId('T1'), $item, 5)), 'INSUFFICIENT_STOCK'],
        'zárolás, kivezetett cikk' => ['A', $discontinue, null],
        'feloldás, nincs akadály' => ['Z', static fn (World $w) => null, null],
        'feloldás, nyitott jelzés' => ['Z', static fn (World $w) => $w->reportNoFit(), 'ITEM_HAS_NO_FIT_REPORT'],
        'feloldás, folyó áthelyezés' => ['Z', static fn (World $w, int $item) => $w->do('trouble_shooter', 'startTransfer', $item, 'B'), 'ITEM_IN_TRANSFER'],
        'feloldás, leltár a zárolt helyen' => ['Z', static fn (World $w) => $w->setLocationStatus('Z', 'COUNTING'), 'LOCATION_STATUS_NOT_ALLOWED'],
        'feloldás, lezárt standard hely' => ['Z', static fn (World $w) => $w->setLocationStatus('A', 'LOCKED'), 'LOCATION_STATUS_NOT_ALLOWED'],
        'feloldás, kivezetett cikk' => ['Z', $discontinue, 'ITEM_STATUS_NOT_ALLOWED'],
    ] as $case => [$source, $prepare, $code]) {
        $suite->integration("Az akadály az indítás hibájával azonos: {$case}", static function (World $w) use ($login, $write, $block, $unblock, $target, $sameError, $withBlocked, $source, $prepare, $code): void {
            [, $item] = $withBlocked($w);
            $b = $login($w, 'trouble_shooter');
            $prepare($w, $item);
            $before = $w->snapshot();
            $obstacle = $target($b, $source)['obstacle'];
            $w->assertUnchanged($before, 'Az olvasás változást hagyott');
            Assert::same($code, $obstacle['code'] ?? null);
            $sameError($obstacle, $source === 'A' ? $write($b, '/api/blocks', $block(1)) : $write($b, '/api/unblocks', $unblock(1)));
        });
    }

    foreach ([
        'nincs akadály' => [static fn (World $w) => null, null, null],
        'leltár a forráshelyen' => [static fn (World $w) => $w->setLocationStatus('A', 'COUNTING'), 'LOCATION_STATUS_NOT_ALLOWED', 'LOCATION_STATUS_NOT_ALLOWED'],
        'lezárt zárolt hely' => [static fn (World $w) => $w->setLocationStatus('Z', 'LOCKED'), 'LOCATION_STATUS_NOT_ALLOWED', 'LOCATION_STATUS_NOT_ALLOWED'],
        'kivezetett cikk' => [$discontinue, null, 'ITEM_STATUS_NOT_ALLOWED'],
    ] as $case => [$prepare, $blockCode, $unblockCode]) {
        $suite->integration("Az akadály az igazolás hibájával azonos: {$case}", static function (World $w) use ($login, $write, $block, $unblock, $sameError, $withBlocked, $prepare, $blockCode, $unblockCode): void {
            $withBlocked($w);
            $b = $login($w, 'trouble_shooter');
            $tasks = [
                ['blocks', Browser::data($write($b, '/api/blocks', $block(2)))['task_id'], 'Z', $blockCode],
                ['unblocks', Browser::data($write($b, '/api/unblocks', $unblock(2)))['task_id'], 'A', $unblockCode],
            ];
            $prepare($w);
            foreach ($tasks as [$kind, $task, $code, $expected]) {
                $obstacle = Browser::data($b->get("/api/blocks/{$task}"))['obstacle'];
                Assert::same($expected, $obstacle['code'] ?? null, $kind);
                $sameError($obstacle, $write($b, "/api/{$kind}/{$task}/confirm", ['target' => $code]));
            }
        });
    }

    $suite->integration('A felajánlott helyek pontosan azok, ahová az indítás engedi; más cikk helye megnevezve elutasítva', static function (World $w) use ($login, $write, $block, $unblock, $target, $unassigned): void {
        [$owner, $item] = $unassigned($w);
        $foreign = $w->owner('T2');
        $other = $w->item($owner, 'P-2');
        $w->location('Z-MAS', 'BLOCKED');
        $w->location('Z-IDEGEN', 'BLOCKED');
        $w->location('Z-URES', 'BLOCKED');
        $w->location('Z-ZART', 'BLOCKED', 'LOCKED');
        $w->location('N-ZART', 'NEW_PART', 'LOCKED');
        $w->receive($owner, $other, 'Z-MAS', 1, StockStatus::Damaged);
        $w->receive($foreign, $w->item($foreign, 'P-3'), 'Z-IDEGEN', 1, StockStatus::Damaged);
        $w->atNewPart($owner, $other, 'N-MAS', 1);
        $w->atNewPart($owner, $item, 'N-SAJAT', 20);
        $b = $login($w, 'trouble_shooter');
        $offers = [
            [$target($b, 'N-SAJAT')['locations'], ['Z', 'Z-MAS', 'Z-IDEGEN', 'Z-URES', 'Z-ZART'], '/api/blocks', $block(1, ['source' => 'N-SAJAT'])],
            [$target($b, 'Z')['locations'], ['N-SAJAT', 'N', 'N-MAS', 'N-ZART'], '/api/unblocks', $unblock(1)],
        ];
        Assert::same([['Z', 'Z-URES'], ['N-SAJAT', 'N']], array_column($offers, 0), 'Elöl az, ahol a cikk már áll.');
        foreach ($offers as [$offered, $codes, $url, $body]) {
            $allowed = array_filter($codes, static fn (string $code): bool => $write($b, $url, ['target' => $code] + $body)->status === 200);
            Assert::same($offered, array_values($allowed), $url);
        }
        Assert::same(
            ['location' => 'Z-MAS', 'item_number' => 'P-2'],
            Browser::error($write($b, '/api/blocks', $block(1, ['source' => 'N-SAJAT', 'target' => 'Z-MAS'])), 409, 'LOCATION_HAS_OTHER_ITEM')['details'],
        );
    });

    $suite->integration('A beolvasás hibái az indításéval azonosak; a nem itt álló cikk 200, akadállyal', static function (World $w) use ($login, $write, $block, $target): void {
        [$owner] = $w->example();
        $w->item($owner, 'P-2', '222');
        $w->item($owner, '222');
        $w->item($w->owner('T2'), 'P-IDEGEN');
        $w->location('UZ', 'BLOCKED');
        $w->location('CS', 'PACKING');
        $b = $login($w, 'trouble_shooter');
        $before = $w->snapshot();
        foreach ([
            ['NINCS', 'P-1', 404, 'LOCATION_NOT_FOUND'], ['B', 'P-1', 409, 'INSUFFICIENT_STOCK'], ['A', 'P-9', 404, 'ITEM_NOT_FOUND'],
            ['A', 'P-IDEGEN', 404, 'ITEM_NOT_FOUND'], ['A', '222', 409, 'ITEM_AMBIGUOUS'],
        ] as [$source, $code, $status, $error]) {
            $read = Browser::error($b->get("/api/blocks/target?source={$source}&code={$code}"), $status, $error);
            Assert::same(Browser::error($write($b, '/api/blocks', $block(1, ['source' => $source, 'item_code' => $code])), $status, $error), $read, "{$source} {$code}");
        }
        foreach (['CS', $w->zone()] as $code) {
            Browser::error($b->get("/api/blocks/target?source={$code}&code=P-1"), 409, 'LOCATION_WRONG_TYPE');
        }
        Browser::error($b->get('/api/blocks/target?source=UZ&code=P-1'), 409, 'INSUFFICIENT_STOCK');
        $shown = $target($b, 'A', 'P-2');
        Assert::same([[], 'INSUFFICIENT_STOCK'], [$shown['stock'], $shown['obstacle']['code']]);
        $w->assertUnchanged($before, 'Az olvasás vagy az elutasított indítás változást hagyott');
    });

    // ---------------------------------------------------------------- Hozzáférés

    $suite->integration('AC-117 Idegen feladat és hely válasza a nem létezőével azonos 404, a lista és az ajánlott hely sem árulja el', static function (World $w) use ($login, $write, $block, $unblock, $withBlocked): void {
        $codes = "('stock.block', 'transfer.confirm')";
        $w->sql("INSERT INTO role_permissions SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'owner_user' AND p.code IN {$codes}");
        try {
            $withBlocked($w);
            $foreignTasks = [
                'blocks' => $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 1, 'Z', StockStatus::Damaged)->taskId,
                'unblocks' => $w->do('trouble_shooter', 'startUnblock', 'Z', 'P-1', StockStatus::Damaged, 1)->taskId,
            ];
            $owner = $w->owner('T2');
            $w->atNewPart($owner, $w->item($owner, 'P-1'), 'N9', 5);
            $w->location('Z9', 'BLOCKED');
            $b = $login($w, 'owner_user', $owner);
            $before = $w->snapshot();
            $task = [];
            foreach ([...array_values($foreignTasks), 999_999_999] as $id) {
                $task[] = Browser::error($b->get("/api/blocks/{$id}"), 404, 'TASK_NOT_FOUND');
                $task[] = Browser::error($write($b, "/api/blocks/{$id}/cancel"), 404, 'TASK_NOT_FOUND');
                foreach (['blocks', 'unblocks'] as $kind) {
                    $task[] = Browser::error($write($b, "/api/{$kind}/{$id}/confirm", ['target' => 'Z']), 404, 'TASK_NOT_FOUND');
                }
            }
            Assert::same(1, count(array_unique($task, SORT_REGULAR)), 'Az idegen és a nem létező feladat válasza azonos.');
            $places = [];
            foreach (['A', 'Z', 'NINCS'] as $code) {
                $places[] = Browser::error($b->get("/api/blocks/target?source={$code}&code=P-1"), 404, 'LOCATION_NOT_FOUND');
                $places[] = Browser::error($write($b, '/api/blocks', $block(1, ['source' => $code])), 404, 'LOCATION_NOT_FOUND');
                $places[] = Browser::error($write($b, '/api/blocks', $block(1, ['source' => 'N9', 'target' => $code])), 404, 'LOCATION_NOT_FOUND');
                $places[] = Browser::error($write($b, '/api/unblocks', $unblock(1, ['source' => $code])), 404, 'LOCATION_NOT_FOUND');
            }
            Assert::same(1, count(array_unique($places, SORT_REGULAR)), 'Az idegen és a nem létező hely válasza azonos.');
            Assert::same([], Browser::data($b->get('/api/blocks'))['tasks']);
            Assert::same(['Z9'], Browser::data($b->get('/api/blocks/target?source=N9&code=P-1'))['locations']);
            $w->assertUnchanged($before, 'Az elutasított kérés változást hagyott');
            $own = Browser::data($write($b, '/api/blocks', $block(1, ['source' => 'N9', 'target' => 'Z9'])))['task_id'];
            Assert::same([$own], array_column(Browser::data($b->get('/api/blocks'))['tasks'], 'id'));
        } finally {
            $w->sql("DELETE rp FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id
                WHERE r.code = 'owner_user' AND p.code IN {$codes}");
        }
    });

    $suite->integration('Áthelyezési feladat azonosítójára az olvasás 404, az írás TASK_WRONG_TYPE; a listában nem szerepel', static function (World $w) use ($login, $write): void {
        [, $item] = $w->example();
        $task = $w->do('trouble_shooter', 'startTransfer', $item, 'B')->taskId;
        $b = $login($w, 'trouble_shooter');
        $before = $w->snapshot();
        Browser::error($b->get("/api/blocks/{$task}"), 404, 'TASK_NOT_FOUND');
        Assert::same([], Browser::data($b->get('/api/blocks'))['tasks']);
        foreach (["blocks/{$task}/confirm", "unblocks/{$task}/confirm", "blocks/{$task}/cancel"] as $path) {
            Browser::error($write($b, "/api/{$path}", ['target' => 'B']), 409, 'TASK_WRONG_TYPE');
        }
        $w->assertUnchanged($before, 'Az elutasított kérés változást hagyott');
    });

    foreach (['az igazolás' => true, 'a lemondás' => false] as $label => $confirmFirst) {
        $suite->integration("AC-174 Igazolás és lemondás egyszerre, {$label} az első: a második elutasítva, deadlock nélkül", static function (World $w) use ($confirmFirst): void {
            [, $item] = $w->example();
            $task = $w->do('trouble_shooter', 'startBlock', 'A', 'P-1', StockStatus::Available, 5, 'Z', StockStatus::Damaged)->taskId;
            $calls = [$w->call('warehouse_worker', 'confirmBlock', $task, 'Z'), $w->call('trouble_shooter', 'cancelBlocking', $task)];
            [$first, $second] = $w->race(...($confirmFirst ? $calls : array_reverse($calls)));
            $first->assertSuccess();
            $second->assertRefused(ErrorCode::TaskClosed);
            Assert::same($confirmFirst ? [[35, 30], [5, 0]] : [[40, 30], null], [$w->stock($item, 'A'), $w->stock($item, 'Z', 'DAMAGED')]);
            Assert::same([[], []], [$first->databaseErrors, $second->databaseErrors]);
        });
    }

    $suite->integration('A lekérdezések száma a feladatokéval nem nő, a felajánlott helyekével legfeljebb tíz helyig', static function (World $w) use ($login): void {
        [$owner] = $w->example();
        $start = static fn (string $from, string $number, string $to): int
            => $w->do('trouble_shooter', 'startBlock', $from, $number, StockStatus::Available, 1, $to, StockStatus::Damaged)->taskId;
        $task = $start('A', 'P-1', 'Z');
        $b = $login($w, 'trouble_shooter');
        $measure = static function () use ($w, $b, $task): array {
            $counts = [];
            foreach (['/api/blocks', "/api/blocks/{$task}", '/api/blocks/target?source=A&code=P-1'] as $url) {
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
        for ($i = 1; $i <= 8; $i++) {
            $w->stocked($owner, "M-{$i}", "S-{$i}", 2);
            $w->location("ZM-{$i}", 'BLOCKED');
            $start("S-{$i}", "M-{$i}", "ZM-{$i}");
        }
        // Saját további feladatok a felajánlott Z helyen: ezek sem kérnek újabb lekérdezést.
        $start('A', 'P-1', 'Z');
        $start('A', 'P-1', 'Z');
        Assert::same($few, $measure());
        Assert::true(max($few) <= 16, 'Túl sok lekérdezés: ' . json_encode($few));

        // Üres, feladat nélküli helyek: a jelöltek száma tíznél megáll, jelöltenként legfeljebb két lekérdezéssel.
        $url = '/api/blocks/target?source=A&code=P-1';
        $add = static function (int $from, int $to) use ($w): void {
            for ($i = $from; $i <= $to; $i++) {
                $w->location("ZU-{$i}", 'BLOCKED');
            }
        };
        $add(10, 18);
        Assert::same(10, count(Browser::data($b->get($url))['locations']));
        $ten = $measure();
        Assert::true($ten[$url] <= $few[$url] + 18 && $ten[$url] <= 34, 'Túl sok lekérdezés: ' . json_encode($ten));
        Assert::same(array_diff_key($few, [$url => 1]), array_diff_key($ten, [$url => 1]));
        $add(19, 30);
        Assert::same($ten, $measure(), 'Tíz jelölt fölött a lekérdezések száma már nem nő.');
    });

    $suite->integration('Az oldalak csak keretek: nem létező azonosítónál is megjelennek, adat nélkül', static function (World $w) use ($login, $block): void {
        $w->example();
        $b = $login($w, 'trouble_shooter');
        foreach (['/m/blocks', '/m/blocks/new', '/m/blocks/98765'] as $path) {
            $response = $b->get($path);
            Assert::same(200, $response->status, $path);
            Assert::notContains('T1 Kitalált', $response->body, $path);
            Assert::notContains('P-1', $response->body, $path);
            str_contains($path, '98765') && Assert::contains('98765', $response->body, "{$path}: azonosító");
        }
        Assert::same(403, $login($w, 'warehouse_worker')->get('/m/blocks/new')->status);
    });
};
