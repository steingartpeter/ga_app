<?php

declare(strict_types=1);

use App\Core\Response;
use App\Core\Route;
use App\Domain\Item\ItemDimensions;
use App\Domain\Shared\ErrorCode;
use App\Domain\Stock\StockStatus;
use App\Domain\User\Permission;
use Tests\Support\Assert;
use Tests\Support\Browser;
use Tests\Support\Call;
use Tests\Support\Suite;
use Tests\Support\World;

/**
 * A betárolás, az új cikkek, a jelzések és az áthelyezések végpontjai a teljes webalkalmazáson át (spec-04, M5–M9;
 * docs/api.md, „Betárolás, új cikkek, áthelyezés”). Minden adat kitalált.
 */
return static function (Suite $suite): void {
    $login = static function (World $w, string $role, int ...$owners): Browser {
        $w->web()->account("u.{$role}", [$role], $owners);

        return $w->web()->loggedIn("u.{$role}", 'mobile');
    };
    /** Írás új vagy megadott kérésazonosítóval. */
    $write = static fn (Browser $b, string $url, array $body = [], ?string $id = null): Response
        => $b->post($url, ['request_id' => $id ?? Call::newRequestId()->value] + $body);
    $put = static fn (string $source, string $code, int $quantity, string $target): array => [
        'source' => $source, 'item_code' => $code, 'quantity' => $quantity, 'target' => $target,
    ];
    $dimensions = static fn (int $length = 400, int $width = 300, int $height = 200, int $weight = 2500): array => [
        'length_mm' => $length, 'width_mm' => $width, 'height_mm' => $height, 'weight_g' => $weight,
    ];
    $target = static fn (Browser $b, string $source, string $code): array
        => Browser::data($b->get('/api/putaway/target?' . http_build_query(['source' => $source, 'code' => $code])));
    /** E szakasz végpontjai. @return list<Route> */
    $routes = static fn (World $w): array => array_values(array_filter(
        $w->web()->http->router->routes(),
        static fn (Route $r): bool
            => preg_match('~\A/api/(stock|locations|putaway|putaways|new-parts|items/\{id\}|assignments|no-fit-reports|transfers)(/|\z)~', $r->pattern) === 1,
    ));
    /** Az olvasott akadály és az írás hibája kódban, szövegben és részletekben azonos. */
    $sameError = static function (?array $obstacle, Response $response, string $case): void {
        if ($obstacle === null) {
            Browser::data($response);

            return;
        }
        $error = Browser::error($response, 409, $obstacle['code']);
        Assert::same($obstacle, $error + ['details' => []], $case);
    };
    /** Zárolási feladat, amely a megadott helyről indul. */
    $block = static fn (World $w, string $from, string $number, int $quantity): int
        => $w->do('trouble_shooter', 'startBlock', $from, $number, StockStatus::Available, $quantity, 'Z', StockStatus::Damaged)->taskId;
    /** Kijelölt helyű cikk maradékkal: A 40/30, az N új cikk helyen 60 darab; B, C szabad, Z zárolt hely. @return array{int, int} */
    $split = static function (World $w): array {
        $owner = $w->owner('T1');
        foreach (['A' => 'STORAGE', 'B' => 'STORAGE', 'C' => 'STORAGE', 'Z' => 'BLOCKED'] as $code => $type) {
            $w->location($code, $type);
        }
        $item = $w->item($owner, 'P-1');
        $w->atNewPart($owner, $item, 'N1', 40);
        $w->atNewPart($owner, $item, 'N', 60);
        $w->run($w->assignCall('N1', 'P-1', 'A'));
        $w->run($w->reserveCall($owner, $item, 30));

        return [$owner, $item];
    };
    /** Könyvelés az example() nyitott kollijából a végpontokon át. */
    $unpack = static fn (World $w, Browser $b, int $quantity, string $location = 'A'): Response => $write(
        $b,
        "/api/packages/{$w->openPackage}/receipts",
        ['item_code' => 'P-1', 'location' => $location, 'quantity' => $quantity, 'status' => 'AVAILABLE', 'surplus_confirmed' => false],
    );
    /** A tulajdonosi felhasználó a tesztben e szakasz minden jogát megkapja, így a szűrés HTTP-n át is vizsgálható. */
    $withLimitedUser = static function (World $w, callable $body): void {
        $codes = "('putaway.confirm', 'putaway.report', 'putaway.resolve', 'transfer.start', 'transfer.manage', 'transfer.confirm', 'assignment.create')";
        $w->sql("INSERT INTO role_permissions SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'owner_user' AND p.code IN {$codes}");
        try {
            $body();
        } finally {
            $w->sql("DELETE rp FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id
                WHERE r.code = 'owner_user' AND p.code IN {$codes}");
        }
    };

    // ---------------------------------------------------------------- Alak

    $suite->integration('AC-125 Minden olvasás a leírt mezőket adja, ISO időponttal', static function (World $w) use ($login, $dimensions, $block): void {
        [$owner, $item] = $w->example();
        $new = $w->item($owner, 'P-2', measured: false);
        $w->atNewPart($owner, $new, 'N', 5);
        $b = $login($w, 'trouble_shooter');
        $item1 = ['item_id' => $item, 'item_number' => 'P-1', 'item_name' => 'Próbacikk', 'item_status' => 'ACTIVE', 'owner_id' => $owner, 'owner_name' => 'T1 Kitalált Kft.'];
        $item2 = ['item_id' => $new, 'item_number' => 'P-2'] + $item1;
        $sorted = static function (array $values): array {
            ksort($values);

            return $values;
        };
        $same = static fn (array $expected, array $actual, string $name) => Assert::same($sorted($expected), $sorted($actual), $name);
        $iso = static fn (string $time) => Assert::true(preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $time) === 1, $time);

        $same([
            'barcode' => 'A', 'type' => 'STORAGE', 'status' => 'ACTIVE', 'assigned_item' => $item1, 'transfer_obstacle' => null,
            'stock' => [$item1 + ['stock_status' => 'AVAILABLE', 'quantity' => 40, 'reserved_quantity' => 30, 'free_quantity' => 10]],
        ], Browser::data($b->get('/api/stock/location?barcode=A')), 'hely');
        $same(
            ['barcode' => 'B', 'type' => 'STORAGE', 'status' => 'ACTIVE', 'assigned_item' => null, 'transfer_obstacle' => null, 'stock' => []],
            Browser::data($b->get('/api/stock/location?barcode=%20B%20')),
            'üres hely',
        );
        $target = Browser::data($b->get('/api/putaway/target?source=N&code=p-2'));
        Assert::same(['ITEM_HAS_NO_LOCATION', ['code', 'message', 'details']], [$target['obstacle']['code'], array_keys($target['obstacle'])]);
        $same($item2 + ['source' => 'N', 'free_quantity' => 5, 'target' => null, 'obstacle' => $target['obstacle']], $target, 'cél');
        $same($item2 + [
            'dimensions' => null, 'locations' => [['barcode' => 'N', 'quantity' => 5]], 'standard_location' => null, 'obstacle' => null,
        ], Browser::data($b->get('/api/new-parts'))['items'][0], 'új cikk');
        $same(['locations' => ['B', 'C'], 'total' => 2], Browser::data($b->get('/api/locations/free')), 'szabad helyek');

        $report = $w->reportNoFit();
        $listed = Browser::data($b->get('/api/no-fit-reports'))['reports'];
        $iso($listed[0]['reported_at']);
        $row = $item1 + [
            'id' => $report, 'status' => 'OPEN', 'quantity' => 60, 'package_id' => $w->openPackage, 'package_number' => 'K-2', 'standard_location' => 'A',
            'reported_by' => $w->column('SELECT display_name FROM users WHERE id = ?', [$w->actor('warehouse_worker')->userId])[0],
            'reported_at' => $listed[0]['reported_at'],
        ];
        $same($row, $listed[0], 'jelzés a listában');
        $details = [
            'dimensions' => $dimensions(300, 200, 100, 1500), 'standard_quantity' => 40, 'standard_reserved_quantity' => 30,
            'total_quantity' => 100, 'closed_by' => null, 'closed_at' => null, 'transfer_id' => null, 'obstacle' => null,
        ];
        $same($row + $details, Browser::data($b->get("/api/no-fit-reports/{$report}")), 'nyitott jelzés');

        $task = $w->do('trouble_shooter', 'resolveNoFit', $report, 'B')->taskId;
        $closed = Browser::data($b->get("/api/no-fit-reports/{$report}"));
        $iso($closed['closed_at']);
        $same([
            'status' => 'RESOLVED', 'total_quantity' => null, 'closed_at' => $closed['closed_at'], 'transfer_id' => $task,
            'closed_by' => $w->column('SELECT display_name FROM users WHERE id = ?', [$w->actor('trouble_shooter')->userId])[0],
        ] + $row + $details, $closed, 'rendezett jelzés');
        Assert::same([], Browser::data($b->get('/api/no-fit-reports'))['reports']);

        $transfer = Browser::data($b->get('/api/transfers'))['transfers'][0];
        $iso($transfer['created_at']);
        $same($item1 + [
            'id' => $task, 'status' => 'PENDING', 'quantity' => 40, 'no_fit_report_id' => $report,
            'package_id' => $w->openPackage, 'package_number' => 'K-2',
            'source' => 'A', 'target' => 'B', 'previous_target' => null, 'executor_id' => null, 'executor_name' => null,
            'started_by' => $closed['closed_by'], 'created_at' => $transfer['created_at'],
        ], $transfer, 'áthelyezés');
        Assert::same($transfer, Browser::data($b->get("/api/transfers/{$task}")), 'A lista és az adatlap azonos.');

        // Lemondás után a jelzés újra nyitott, a lemondott feladat nem az övé.
        $w->do('trouble_shooter', 'cancelTransfer', $task);
        $same($row + $details, Browser::data($b->get("/api/no-fit-reports/{$report}")), 'újra nyitott jelzés');
        $w->do('trouble_shooter', 'cancelNoFitReport', $report);
        $cancelled = Browser::data($b->get("/api/no-fit-reports/{$report}"));
        Assert::same(['CANCELLED', null, null, null], [$cancelled['status'], $cancelled['total_quantity'], $cancelled['transfer_id'], $cancelled['obstacle']]);

        // Zárolási feladat áthelyezésként nem kérhető le, és nem is kezelhető.
        $blocking = $block($w, 'A', 'P-1', 1);
        Browser::error($b->get("/api/transfers/{$blocking}"), 404, 'TASK_NOT_FOUND');
        Assert::same([], Browser::data($b->get('/api/transfers'))['transfers']);
    });

    $suite->integration('A hely tartalma minden állapotot mutat, a nulla készletű standard hely a cikkét is', static function (World $w) use ($login): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('Z', 'BLOCKED');
        $w->receive($owner, $item, 'Z', 4, StockStatus::Damaged);
        $w->setItemStatus($item, 'DISCONTINUED');
        $w->receive($owner, $item, 'Z', 3);
        $w->setItemStatus($item, 'ACTIVE');
        $w->location('A');
        $w->sql('UPDATE locations SET owner_id = ? WHERE barcode = ?', [$owner, 'A']);
        $w->sql('INSERT INTO location_assignments (owner_id, item_id, location_id, created_by) VALUES (?, ?, ?, ?)', [$owner, $item, $w->locations['A'], $w->userId()]);
        $b = $login($w, 'warehouse_worker');
        $shown = Browser::data($b->get('/api/stock/location?barcode=Z'));
        $quantities = array_column($shown['stock'], 'free_quantity', 'stock_status');
        ksort($quantities);
        Assert::same([['DAMAGED' => 4, 'ON_HOLD' => 3], null, null], [$quantities, $shown['assigned_item'], $shown['transfer_obstacle']]);
        $empty = Browser::data($b->get('/api/stock/location?barcode=A'));
        Assert::same([$item, [], 'INSUFFICIENT_STOCK'], [$empty['assigned_item']['item_id'], $empty['stock'], $empty['transfer_obstacle']['code']]);
        // Az átvételi zónában kipakolásra váró kolli készlete sehol nem látszik.
        $w->package($owner, [[$item, 5]]);
        $zone = Browser::data($b->get("/api/stock/location?barcode={$w->zone()}"));
        Assert::same(['RECEIVING', null, null, []], [$zone['type'], $zone['assigned_item'], $zone['transfer_obstacle'], $zone['stock']]);
        Browser::error($b->get('/api/stock/location?barcode=NINCS'), 404, 'LOCATION_NOT_FOUND');
        Assert::same('barcode', Browser::error($b->get('/api/stock/location'), 422, 'INVALID_INPUT')['details']['field']);
    });

    // ---------------------------------------------------------------- Betárolás

    $suite->integration('AC-152 Maradék új cikk helyről: a standard hely látszik; más helyre nincs könyvelés, a helyesre egyszer', static function (World $w) use ($login, $write, $put, $target, $split): void {
        [, $item] = $split($w);
        $b = $login($w, 'warehouse_worker');
        Assert::same(['A', 60, null], array_map(static fn (string $key): mixed => $target($b, 'N', 'P-1')[$key], ['target', 'free_quantity', 'obstacle']));
        $before = $w->snapshot();
        $error = Browser::error($write($b, '/api/putaways', $put('N', 'P-1', 20, 'B')), 409, 'WRONG_LOCATION');
        Assert::same(['expected_location' => 'A'], $error['details']);
        Assert::same(60, Browser::error($write($b, '/api/putaways', $put('N', 'P-1', 61, 'A')), 409, 'INSUFFICIENT_STOCK')['details']['free']);
        $w->assertUnchanged($before, 'Az elutasított betárolás változást hagyott');

        $id = Call::newRequestId()->value;
        $result = Browser::data($write($b, '/api/putaways', $put('N', 'P-1', 20, 'A'), $id));
        Assert::same($result, Browser::data($write($b, '/api/putaways', $put('N', 'P-1', 20, 'A'), $id)), 'Ismételt kérés');
        Browser::error($write($b, '/api/putaways', $put('N', 'P-1', 21, 'A'), $id), 409, 'REQUEST_ID_REUSED');
        Assert::same([[60, 30], [40, 0], 40], [$w->stock($item, 'A'), $w->stock($item, 'N'), $target($b, 'N', 'P-1')['free_quantity']]);
    });

    $suite->integration('AC-143 Új cikk helyről standard hely nélkül nem vihető tovább; más típusú helyről sem', static function (World $w) use ($login, $write, $put, $target, $sameError): void {
        $owner = $w->owner('T1');
        $w->location('A');
        $w->atNewPart($owner, $w->item($owner, 'P-1'), 'N', 5);
        $b = $login($w, 'warehouse_worker');
        $shown = $target($b, 'N', 'P-1');
        Assert::same(['ITEM_HAS_NO_LOCATION', null, 5], [$shown['obstacle']['code'], $shown['target'], $shown['free_quantity']]);
        $before = $w->snapshot();
        $sameError($shown['obstacle'], $write($b, '/api/putaways', $put('N', 'P-1', 1, 'A')), 'új cikk helye');
        $w->assertUnchanged($before, 'Az elutasított betárolás változást hagyott');
    });

    $suite->integration('A beolvasás hibái a betároláséival azonosak', static function (World $w) use ($login, $write, $put): void {
        $owner = $w->owner('T1');
        $foreign = $w->owner('T2');
        $w->location('N', 'NEW_PART');
        $w->location('URES', 'NEW_PART');
        $w->zone();
        $w->location('A');
        $w->receive($owner, $w->item($owner, 'P-1', '111'), 'N', 5);
        $w->item($owner, '111');
        $w->item($foreign, 'P-IDEGEN');
        $b = $login($w, 'warehouse_worker');
        $before = $w->snapshot();
        foreach ([
            ['NINCS', 'P-1', 404, 'LOCATION_NOT_FOUND'], ['A', 'P-1', 409, 'LOCATION_WRONG_TYPE'], ['ZONA', 'P-1', 409, 'LOCATION_WRONG_TYPE'], ['URES', 'P-1', 409, 'INSUFFICIENT_STOCK'],
            ['N', 'P-9', 404, 'ITEM_NOT_FOUND'], ['N', 'P-IDEGEN', 404, 'ITEM_NOT_FOUND'], ['N', '111', 409, 'ITEM_AMBIGUOUS'],
        ] as [$source, $code, $status, $error]) {
            $read = Browser::error($b->get("/api/putaway/target?source={$source}&code={$code}"), $status, $error);
            Assert::same(Browser::error($write($b, '/api/putaways', $put($source, $code, 1, 'A')), $status, $error), $read, "{$source} {$code}");
        }
        foreach (['source=N' => 'code', 'code=P-1' => 'source'] as $query => $field) {
            Assert::same($field, Browser::error($b->get("/api/putaway/target?{$query}"), 422, 'INVALID_INPUT')['details']['field']);
        }
        $w->assertUnchanged($before, 'Az olvasás vagy az elutasított betárolás változást hagyott');
    });

    // Előkészítés a maradékkal: elvárt akadály.
    foreach ([
        'nincs akadály' => [static fn (World $w) => null, null],
        'nyitott jelzés' => [static function (World $w): void {
            $package = $w->package($w->ownerId('T1'), [[$w->column("SELECT id FROM items WHERE item_number = 'P-1'")[0], 5]]);
            $w->do('warehouse_worker', 'reportNoFit', $package, 'P-1', 5);
        }, 'ITEM_HAS_NO_FIT_REPORT'],
        'folyó áthelyezés' => [static fn (World $w) => $w->do('trouble_shooter', 'startTransfer', $w->column("SELECT id FROM items WHERE item_number = 'P-1'")[0], 'B'), 'ITEM_IN_TRANSFER'],
        'lezárt új cikk hely' => [static fn (World $w) => $w->setLocationStatus('N', 'LOCKED'), 'LOCATION_STATUS_NOT_ALLOWED'],
        'leltár a standard helyen' => [static fn (World $w) => $w->setLocationStatus('A', 'COUNTING'), 'LOCATION_STATUS_NOT_ALLOWED'],
        'kivezetett cikk' => [static fn (World $w) => $w->sql("UPDATE items SET status = 'DISCONTINUED' WHERE item_number = 'P-1'"), 'ITEM_STATUS_NOT_ALLOWED'],
        'teljesen lefoglalt áru' => [static fn (World $w) => $block($w, 'N', 'P-1', 60), 'INSUFFICIENT_STOCK'],
    ] as $case => [$prepare, $code]) {
        $suite->integration("Az akadály a betárolás hibájával azonos: {$case}", static function (World $w) use ($login, $write, $put, $target, $sameError, $split, $case, $prepare, $code): void {
            $split($w);
            $prepare($w);
            $b = $login($w, 'warehouse_worker');
            $before = $w->snapshot();
            $shown = $target($b, 'N', 'P-1');
            Assert::same($code, $shown['obstacle']['code'] ?? null);
            $w->assertUnchanged($before, 'Az olvasás változást hagyott');
            $sameError($shown['obstacle'], $write($b, '/api/putaways', $put('N', 'P-1', 1, $shown['target'])), $case);
        });
    }

    // ---------------------------------------------------------------- Szabad helyek

    $suite->integration('A szabad helyek listája az áthelyezés szabályával egyezik; keresés, korlát, összdarabszám', static function (World $w) use ($login, $write): void {
        [$owner, $item] = $w->example();
        $other = $w->stocked($owner, 'P-2', 'FOGLALT', 5);
        foreach (['CEL', 'ZART', 'INAKTIV', 'a%1', 'a_2', 'Á-3'] as $code) {
            $w->location($code);
        }
        $w->setLocationStatus('ZART', 'LOCKED');
        $w->setLocationStatus('INAKTIV', 'INACTIVE');
        $w->do('trouble_shooter', 'startTransfer', $other, 'CEL');
        $b = $login($w, 'trouble_shooter');
        $free = static fn (string $q = ''): array => Browser::data($b->get('/api/locations/free' . ($q === '' ? '' : '?q=' . rawurlencode($q))));
        $listed = $free()['locations'];
        $allowed = array_values(array_filter($w->column("SELECT barcode FROM locations WHERE barcode <> 'A' ORDER BY barcode"), static function (string $code) use ($w, $b, $write, $item): bool {
            $response = $write($b, '/api/transfers', ['item_id' => $item, 'target' => $code]);
            if ($response->status !== 200) {
                return false;
            }
            $w->do('trouble_shooter', 'cancelTransfer', Browser::data($response)['task_id']);

            return true;
        }));
        Assert::same($allowed, $listed);
        Assert::same(['B', 'C', 'a%1', 'a_2', 'Á-3'], $listed);
        foreach (['b' => ['B'], '%' => ['a%1'], '_' => ['a_2'], 'A' => ['a%1', 'a_2'], 'á' => ['Á-3'], 'nincs' => []] as $q => $expected) {
            Assert::same(['locations' => $expected, 'total' => count($expected)], $free((string) $q), (string) $q);
        }
        for ($i = 100; $i < 155; $i++) {
            $w->location("X-{$i}");
        }
        $many = $free('x-');
        Assert::same([50, 55, 'X-100'], [count($many['locations']), $many['total'], $many['locations'][0]]);
    });

    // ---------------------------------------------------------------- „Nem fér el” és áthelyezés

    $suite->integration('AC-138, AC-139, AC-140, AC-141 Részbeni betárolás, jelzés, rendezés és az áthelyezés igazolása', static function (World $w) use ($login, $write, $unpack): void {
        [$owner, $item] = $w->example();
        $worker = $login($w, 'warehouse_worker');
        $shooter = $login($w, 'trouble_shooter');
        $manager = $login($w, 'warehouse_manager');
        Browser::data($unpack($w, $worker, 20));
        $body = ['package_id' => $w->openPackage, 'item_code' => 'P-1', 'quantity' => 40];
        $id = Call::newRequestId()->value;
        $report = Browser::data($write($worker, '/api/no-fit-reports', $body, $id))['report_id'];
        Assert::same($report, Browser::data($write($worker, '/api/no-fit-reports', $body, $id))['report_id'], 'Ismételt kérés');
        $shown = Browser::data($shooter->get("/api/no-fit-reports/{$report}"));
        Assert::same([40, 60, 100], [$shown['quantity'], $shown['standard_quantity'], $shown['total_quantity']]);
        Assert::same(['report_id' => $report], Browser::error($unpack($w, $worker, 1), 409, 'ITEM_HAS_NO_FIT_REPORT')['details']);
        Assert::same('ITEM_HAS_NO_FIT_REPORT', Browser::error($write($worker, '/api/no-fit-reports', $body), 409, 'ITEM_HAS_NO_FIT_REPORT')['code']);

        // Az időközben foglalttá vált hely nem választható; a dolgozó és a raktárvezető nem rendezheti.
        $w->stocked($owner, 'P-2', 'B', 1);
        $before = $w->snapshot();
        $resolve = "/api/no-fit-reports/{$report}/resolve";
        foreach ([$worker, $manager] as $b) {
            Browser::error($write($b, $resolve, ['target' => 'C']), 403, 'FORBIDDEN');
        }
        Browser::error($write($shooter, $resolve, ['target' => 'B']), 409, 'LOCATION_NOT_FREE');
        $w->assertUnchanged($before, 'Az elutasított rendezés változást hagyott');
        Assert::same(['C'], Browser::data($shooter->get('/api/locations/free'))['locations']);

        $id = Call::newRequestId()->value;
        $result = Browser::data($write($shooter, $resolve, ['target' => 'C'], $id));
        Assert::same($result, Browser::data($write($shooter, $resolve, ['target' => 'C'], $id)), 'Ismételt kérés');
        Browser::error($write($shooter, $resolve, ['target' => 'C']), 409, 'REPORT_CLOSED');
        Browser::error($write($worker, "/api/no-fit-reports/{$report}/cancel"), 409, 'REPORT_CLOSED');
        $task = $result['task_id'];
        Assert::same([1, 60, [60, 30]], [$w->count('transfer_tasks'), $result['quantity'], $w->stock($item, 'A')]);

        $url = "/api/transfers/{$task}";
        $confirm = ['source' => 'A', 'item_code' => 'P-1', 'target' => 'C', 'source_empty' => true];
        Assert::same(
            ['A', 'C', 60, $w->openPackage, 'K-2'],
            array_map(static fn (string $key): mixed => Browser::data($worker->get($url))[$key], ['source', 'target', 'quantity', 'package_id', 'package_number']),
        );
        Browser::error($write($worker, "{$url}/confirm", $confirm), 409, 'TASK_NOT_PICKED_UP');
        Assert::same('A', Browser::error($write($worker, "{$url}/pick-up", ['source' => 'C']), 409, 'WRONG_LOCATION')['details']['expected_location']);
        Browser::data($write($worker, "{$url}/pick-up", ['source' => 'A']));
        Browser::error($write($worker, "{$url}/confirm", ['source_empty' => false] + $confirm), 409, 'SOURCE_NOT_EMPTY');
        Browser::error($write($worker, "{$url}/confirm", ['item_code' => 'P-2'] + $confirm), 409, 'WRONG_ITEM');
        Assert::same('source_empty', Browser::error($write($worker, "{$url}/confirm", ['source_empty' => null] + $confirm), 422, 'INVALID_INPUT')['details']['field']);
        $done = Browser::data($write($worker, "{$url}/confirm", ['found_quantity' => 59] + $confirm));
        Assert::same(['COMPLETED', true], [$done['task_status'], $done['count_request_id'] !== null]);
        Assert::same([[60, 30], null], [$w->stock($item, 'C'), $w->stock($item, 'A')]);
        Assert::same(['COMPLETED', 'u.warehouse_worker neve'], array_values(array_intersect_key(Browser::data($worker->get($url)), ['status' => 1, 'executor_name' => 1])));
        Browser::error($write($worker, "{$url}/pick-up", ['source' => 'A']), 409, 'TASK_CLOSED');
        Assert::same([], Browser::data($worker->get('/api/transfers'))['transfers']);
        // A kolliban maradt darabok már az új helyre kerülnek.
        Assert::same('C', Browser::error($unpack($w, $worker, 40), 409, 'WRONG_LOCATION')['details']['expected_location']);
        Browser::data($unpack($w, $worker, 40, 'C'));
        Assert::same([100, 30], $w->stock($item, 'C'));
    });

    foreach ([
        'leltár a standard helyen' => [static fn (World $w) => $w->setLocationStatus('A', 'COUNTING'), 'LOCATION_STATUS_NOT_ALLOWED'],
        // Lezárt helyről a teljes készlet elvihető, például sérült polc kiürítéséhez.
        'lezárt standard hely' => [static fn (World $w) => $w->setLocationStatus('A', 'LOCKED'), null],
        'nyitott zárolás a standard helyen' => [static fn (World $w) => null, 'OPEN_TASK_ON_LOCATION', true],
        'nincs akadály' => [static fn (World $w) => null, null],
    ] as $case => $setUp) {
        $suite->integration("Az akadály a rendezés hibájával azonos: {$case}", static function (World $w) use ($login, $write, $sameError, $block, $setUp): void {
            $w->example();
            isset($setUp[2]) && $block($w, 'A', 'P-1', 5);
            $report = $w->reportNoFit();
            $setUp[0]($w);
            $b = $login($w, 'trouble_shooter');
            $obstacle = Browser::data($b->get("/api/no-fit-reports/{$report}"))['obstacle'];
            Assert::same($setUp[1], $obstacle['code'] ?? null);
            $sameError($obstacle, $write($b, "/api/no-fit-reports/{$report}/resolve", ['target' => 'B']), 'rendezés');
        });
    }

    $suite->integration('A jelzés visszavonása után a cikk újra betárolható', static function (World $w) use ($login, $write, $unpack): void {
        $w->example();
        $report = $w->reportNoFit();
        $b = $login($w, 'warehouse_worker');
        Assert::same($report, Browser::data($write($b, "/api/no-fit-reports/{$report}/cancel"))['report_id']);
        Browser::data($unpack($w, $b, 60));
    });

    $suite->integration('AC-142 Más megkezdett feladata csak megerősítéssel vehető át, naplózva', static function (World $w) use ($login, $write): void {
        [, $item] = $w->example();
        $task = $w->do('trouble_shooter', 'startTransfer', $item, 'B')->taskId;
        $first = $login($w, 'warehouse_worker');
        $w->web()->account('u.masik', ['warehouse_worker']);
        $second = $w->web()->loggedIn('u.masik', 'mobile');
        $url = "/api/transfers/{$task}/pick-up";
        Browser::data($write($first, $url, ['source' => 'A']));
        $before = $w->snapshot();
        $id = Call::newRequestId()->value;
        foreach ([[], ['take_over' => false], ['take_over' => null]] as $body) {
            $error = Browser::error($write($second, $url, ['source' => 'A'] + $body, $id), 409, 'TASK_TAKEN');
            Assert::same(['executor_name' => 'u.warehouse_worker neve'], $error['details']);
        }
        Assert::same('take_over', Browser::error($write($second, $url, ['source' => 'A', 'take_over' => 1]), 422, 'INVALID_INPUT')['details']['field']);
        $w->assertUnchanged($before, 'Az elutasított felvétel változást hagyott');

        $result = Browser::data($write($second, $url, ['source' => 'A', 'take_over' => true], $id));
        Assert::same($result, Browser::data($write($second, $url, ['source' => 'A', 'take_over' => true], $id)), 'Ismételt kérés');
        // A megerősítés a kérés tartalmának része.
        Browser::error($write($second, $url, ['source' => 'A'], $id), 409, 'REQUEST_ID_REUSED');
        Assert::same(1, $w->count('audit_log', "action = 'transfer.take_over'"));
        Assert::same('u.masik neve', Browser::data($first->get("/api/transfers/{$task}"))['executor_name']);

        // Igazolni már csak az új végrehajtó tud, hibás szkennelésnél is ez az első hiba.
        $confirm = ['source' => 'A', 'item_code' => 'P-1', 'target' => 'B', 'source_empty' => true];
        $before = $w->snapshot();
        foreach ([$confirm, ['source' => 'C'] + $confirm] as $body) {
            $error = Browser::error($write($first, "/api/transfers/{$task}/confirm", $body), 409, 'TASK_TAKEN');
            Assert::same(['executor_name' => 'u.masik neve'], $error['details']);
        }
        $w->assertUnchanged($before, 'Az elutasított igazolás változást hagyott');
        $id = Call::newRequestId()->value;
        $done = Browser::data($write($second, "/api/transfers/{$task}/confirm", $confirm, $id));
        Assert::same(['COMPLETED', [40, 30]], [$done['task_status'], $w->stock($item, 'B')]);
        Assert::same($done, Browser::data($write($second, "/api/transfers/{$task}/confirm", $confirm, $id)), 'Ismételt kérés');
    });

    $suite->integration('Célhely módosítása és lemondás: a korábbi célhely látszik, amíg nem igazolták', static function (World $w) use ($login, $write): void {
        $w->example();
        $task = $w->resolveNoFit();
        $url = "/api/transfers/{$task}";
        $worker = $login($w, 'warehouse_worker');
        $b = $login($w, 'warehouse_manager');
        Browser::data($write($worker, "{$url}/pick-up", ['source' => 'A']));
        Browser::error($write($b, "{$url}/change-target", ['target' => 'A']), 409, 'LOCATION_NOT_FREE');
        Browser::data($write($b, "{$url}/change-target", ['target' => 'C']));
        $shown = Browser::data($b->get($url));
        Assert::same(['C', 'B'], [$shown['target'], $shown['previous_target']]);
        $cancel = ['source' => 'A'];
        Browser::error($write($b, "{$url}/cancel", $cancel), 409, 'PREVIOUS_TARGET_NOT_CONFIRMED');
        Assert::same('B', Browser::error($write($worker, "{$url}/previous-target-empty", ['location' => 'C']), 409, 'WRONG_LOCATION')['details']['expected_location']);
        Browser::data($write($worker, "{$url}/previous-target-empty", ['location' => 'B']));
        Browser::error($write($worker, "{$url}/previous-target-empty", ['location' => 'B']), 409, 'NO_PREVIOUS_TARGET');
        // Megkezdett feladatnál a forráshely szkennelése kell.
        foreach ([[], ['source' => 'B']] as $body) {
            Assert::same('A', Browser::error($write($b, "{$url}/cancel", $body), 409, 'WRONG_LOCATION')['details']['expected_location']);
        }
        Assert::same('CANCELLED', Browser::data($write($b, "{$url}/cancel", $cancel))['task_status']);
        Assert::same('CANCELLED', Browser::data($b->get($url))['status']);
    });

    $suite->integration('Áthelyezések sorrendje: a jelzésből indultak elöl, azon belül a legrégebbi', static function (World $w) use ($login): void {
        [$owner] = $w->example();
        foreach (['D', 'E'] as $code) {
            $w->location($code);
        }
        $first = $w->do('trouble_shooter', 'startTransfer', $w->stocked($owner, 'P-2', 'A2', 1), 'D')->taskId;
        $second = $w->do('trouble_shooter', 'startTransfer', $w->stocked($owner, 'P-3', 'A3', 1), 'E')->taskId;
        $fromReport = $w->resolveNoFit();
        $transfers = Browser::data($login($w, 'warehouse_worker')->get('/api/transfers'))['transfers'];
        Assert::same([$fromReport, $first, $second], array_column($transfers, 'id'));
        Assert::same([$w->openPackage, null], [$transfers[0]['package_id'], $transfers[1]['package_id']]);
        Assert::same(['A2', 1, null], [$transfers[1]['source'], $transfers[1]['quantity'], $transfers[1]['package_number']]);
    });

    // ---------------------------------------------------------------- Új cikk

    $suite->integration('AC-143, AC-144, AC-145 Méretek ütközésvizsgálattal, kijelölés, a másik helyen maradt áru', static function (World $w) use ($login, $write, $put, $dimensions): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1', measured: false);
        $w->location('A');
        $w->atNewPart($owner, $item, 'N1', 10);
        $w->atNewPart($owner, $item, 'N2', 5);
        $b = $login($w, 'trouble_shooter');
        $url = "/api/items/{$item}/dimensions";
        $assign = ['source' => 'N1', 'item_code' => 'P-1', 'target' => 'A'];
        Browser::error($write($b, '/api/assignments', $assign), 409, 'ITEM_HAS_NO_DIMENSIONS');

        $before = $w->snapshot();
        foreach ([
            [$dimensions(), 'previous'], [['previous' => []] + $dimensions(), 'previous'], [['previous' => 5] + $dimensions(), 'previous'],
            [['previous' => ['length_mm' => 1]] + $dimensions(), 'previous.width_mm'],
            [['previous' => null, 'weight_g' => null] + $dimensions(), 'weight_g'],
            [['previous' => null, 'weight_g' => '5'] + $dimensions(), 'weight_g'],
        ] as [$body, $field]) {
            Assert::same($field, Browser::error($b->send('PUT', $url, $body), 422, 'INVALID_INPUT')['details']['field']);
        }
        Browser::error($b->send('PUT', $url, ['previous' => null] + $dimensions(0)), 422, 'INVALID_INPUT');
        $w->assertUnchanged($before, 'Az elutasított mentés változást hagyott');

        Assert::same(['dimensions' => $dimensions()], Browser::data($b->send('PUT', $url, ['previous' => null] + $dimensions())));
        $before = $w->snapshot();
        // Ugyanaz a kérés ismételve siker, új naplósor nélkül; más érték elavult előzménnyel ütközés.
        Browser::data($b->send('PUT', $url, ['previous' => null] + $dimensions()));
        $error = Browser::error($b->send('PUT', $url, ['previous' => null] + $dimensions(1)), 409, 'CONCURRENT_CHANGE');
        Assert::same(['dimensions' => $dimensions()], $error['details']);
        $w->assertUnchanged($before, 'Az ismétlés vagy az ütközés változást hagyott');
        Browser::data($b->send('PUT', $url, ['previous' => $dimensions()] + $dimensions(401)));

        $shown = Browser::data($b->get("/api/new-parts/{$item}"));
        Assert::same([$dimensions(401), null, null], [$shown['dimensions'], $shown['standard_location'], $shown['obstacle']]);
        $result = Browser::data($write($b, '/api/assignments', $assign));
        Assert::same([10, $w->locations['A']], [$result['quantity'], $result['location_id']]);
        $shown = Browser::data($b->get("/api/new-parts/{$item}"));
        Assert::same(['A', [['barcode' => 'N2', 'quantity' => 5]], null], [$shown['standard_location'], $shown['locations'], $shown['obstacle']]);
        Assert::same([], Browser::data($b->get('/api/new-parts'))['items'], 'A kijelölt cikk már nem új.');
        Assert::same(['expected_location' => 'A'], Browser::error($write($b, '/api/assignments', ['source' => 'N2'] + $assign), 409, 'ITEM_HAS_LOCATION')['details']);
        Browser::data($write($b, '/api/putaways', $put('N2', 'P-1', 5, 'A')));
    });

    foreach ([
        'nincs akadály' => [static fn (World $w) => null, null],
        'lezárt új cikk hely' => [static fn (World $w) => $w->setLocationStatus('N', 'LOCKED'), 'LOCATION_STATUS_NOT_ALLOWED'],
        'részben zárolásra váró áru' => [static fn (World $w) => $block($w, 'N', 'P-1', 2), 'OPEN_TASK_ON_LOCATION'],
        'teljesen zárolásra váró áru' => [static fn (World $w) => $block($w, 'N', 'P-1', 5), 'INSUFFICIENT_STOCK'],
        'kivezetett cikk' => [static fn (World $w) => $w->sql("UPDATE items SET status = 'DISCONTINUED'"), 'ITEM_STATUS_NOT_ALLOWED'],
    ] as $case => [$prepare, $code]) {
        $suite->integration("Az akadály a hely kijelölésének hibájával azonos: {$case}", static function (World $w) use ($login, $write, $sameError, $prepare, $code): void {
            $owner = $w->owner('T1');
            $item = $w->item($owner, 'P-1');
            $w->location('A');
            $w->location('Z', 'BLOCKED');
            $w->atNewPart($owner, $item, 'N', 5);
            $prepare($w);
            $b = $login($w, 'trouble_shooter');
            $shown = Browser::data($b->get("/api/new-parts/{$item}"));
            Assert::same($code, $shown['obstacle']['code'] ?? null);
            Assert::same([$shown], Browser::data($b->get('/api/new-parts'))['items'], 'A lista és az adatlap azonos.');
            $sameError($shown['obstacle'], $write($b, '/api/assignments', ['source' => 'N', 'item_code' => 'P-1', 'target' => 'A']), 'kijelölés');
        });
    }

    $suite->integration('Több új cikk helynél elég egy használható; áru nélkül a kijelölés nem lehetséges', static function (World $w) use ($login): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $empty = $w->item($owner, 'P-2');
        $w->atNewPart($owner, $item, 'N1', 5);
        $w->atNewPart($owner, $item, 'N2', 5);
        $w->setLocationStatus('N1', 'LOCKED');
        $b = $login($w, 'trouble_shooter');
        Assert::same(null, Browser::data($b->get("/api/new-parts/{$item}"))['obstacle']);
        $shown = Browser::data($b->get("/api/new-parts/{$empty}"));
        Assert::same([[], 'INSUFFICIENT_STOCK'], [$shown['locations'], $shown['obstacle']['code']]);
    });

    $suite->integration('AC-150 Az áthelyezés után az új cikk helyen maradt áru az új helyre tárolható', static function (World $w) use ($login, $write, $put, $target): void {
        $owner = $w->owner('T1');
        $item = $w->item($owner, 'P-1');
        $w->location('A');
        $w->location('B');
        $w->atNewPart($owner, $item, 'N1', 10);
        $w->atNewPart($owner, $item, 'N2', 5);
        $w->run($w->assignCall('N1', 'P-1', 'A'));
        $shooter = $login($w, 'trouble_shooter');
        $worker = $login($w, 'warehouse_worker');
        $start = ['item_id' => $item, 'target' => 'B'];
        Browser::error($write($worker, '/api/transfers', $start), 403, 'FORBIDDEN');
        $result = Browser::data($write($shooter, '/api/transfers', $start));
        Assert::same([10, 'PENDING'], [$result['quantity'], $result['task_status']]);
        Assert::same($result['task_id'], $target($worker, 'N2', 'P-1')['obstacle']['details']['task_id']);
        $url = "/api/transfers/{$result['task_id']}";
        Browser::data($write($worker, "{$url}/pick-up", ['source' => 'A']));
        Browser::data($write($worker, "{$url}/confirm", ['source' => 'A', 'item_code' => 'P-1', 'target' => 'B', 'source_empty' => true]));
        $shown = $target($worker, 'N2', 'P-1');
        Assert::same(['B', null], [$shown['target'], $shown['obstacle']]);
        Browser::data($write($worker, '/api/putaways', $put('N2', 'P-1', 5, 'B')));
        Assert::same([15, 0], $w->stock($item, 'B'));
    });

    // ---------------------------------------------------------------- Ellenőrzés a könyvelés előtt

    foreach ([
        'nincs akadály' => [static fn (World $w) => null, null],
        'nyitott jelzés' => [static fn (World $w) => $w->reportNoFit(), 'ITEM_HAS_NO_FIT_REPORT'],
        'folyó áthelyezés' => [static fn (World $w, int $item) => $w->do('trouble_shooter', 'startTransfer', $item, 'C'), 'ITEM_IN_TRANSFER'],
        'leltár a helyen' => [static fn (World $w) => $w->setLocationStatus('A', 'COUNTING'), 'LOCATION_STATUS_NOT_ALLOWED'],
        'nyitott zárolás a helyen' => [static fn (World $w) => $block($w, 'A', 'P-1', 5), 'OPEN_TASK_ON_LOCATION'],
    ] as $case => [$prepare, $code]) {
        $suite->integration("A hely áthelyezési akadálya az indítás hibájával azonos: {$case}", static function (World $w) use ($login, $write, $sameError, $case, $prepare, $code): void {
            [, $item] = $w->example();
            $prepare($w, $item);
            $b = $login($w, 'trouble_shooter');
            $obstacle = Browser::data($b->get('/api/stock/location?barcode=A'))['transfer_obstacle'];
            Assert::same($code, $obstacle['code'] ?? null);
            $sameError($obstacle, $write($b, '/api/transfers', ['item_id' => $item, 'target' => 'B']), $case);
        });
    }

    $suite->integration('AC-141 Áthelyezésnél a rossz cikk már a beolvasáskor kiderül, az igazolás hibájával', static function (World $w) use ($login, $write): void {
        $owner = $w->owner('T1');
        $w->location('B');
        $item = $w->stocked($owner, 'P-1', 'A', 5);
        $w->sql("UPDATE items SET barcode = '111' WHERE id = ?", [$item]);
        $w->item($owner, 'P-2');
        $task = $w->do('trouble_shooter', 'startTransfer', $item, 'B')->taskId;
        $b = $login($w, 'warehouse_worker');
        $url = "/api/transfers/{$task}";
        Browser::data($write($b, "{$url}/pick-up", ['source' => 'A']));
        foreach (['P-1', 'p-1', '111'] as $code) {
            Assert::same(['item_id' => $item, 'item_number' => 'P-1', 'item_name' => 'Próbacikk'], Browser::data($b->get("{$url}/item?code={$code}")));
        }
        $before = $w->snapshot();
        foreach (['P-2', 'P-NINCS'] as $code) {
            $read = Browser::error($b->get("{$url}/item?code={$code}"), 409, 'WRONG_ITEM');
            $confirm = ['source' => 'A', 'item_code' => $code, 'target' => 'B', 'source_empty' => true];
            Assert::same(Browser::error($write($b, "{$url}/confirm", $confirm), 409, 'WRONG_ITEM'), $read, $code);
        }
        Assert::same('code', Browser::error($b->get("{$url}/item"), 422, 'INVALID_INPUT')['details']['field']);
        $w->assertUnchanged($before, 'Az ellenőrzés vagy az elutasított igazolás változást hagyott');
    });

    $suite->integration('AC-145 Hely kijelölésénél a nem ott álló cikk WRONG_ITEM, beolvasáskor és könyveléskor is', static function (World $w) use ($login, $write): void {
        $owner = $w->owner('T1');
        $items = [$w->item($owner, 'P-1'), $w->item($owner, 'P-2')];
        $w->location('A');
        $w->location('URES', 'NEW_PART');
        $w->atNewPart($owner, $items[0], 'N1', 5);
        $w->atNewPart($owner, $items[1], 'N2', 5);
        $b = $login($w, 'trouble_shooter');
        $check = static fn (string $source, string $code): Response => $b->get("/api/new-parts/{$items[0]}/item?source={$source}&code={$code}");
        Assert::same(['item_id' => $items[0], 'item_number' => 'P-1', 'item_name' => 'Próbacikk'], Browser::data($check('N1', 'p-1')));
        $before = $w->snapshot();
        foreach ([
            ['N1', 'P-2', 409, 'WRONG_ITEM'], ['N2', 'P-1', 409, 'WRONG_ITEM'], ['N1', 'P-NINCS', 404, 'ITEM_NOT_FOUND'],
            ['URES', 'P-1', 409, 'INSUFFICIENT_STOCK'], ['A', 'P-1', 409, 'LOCATION_WRONG_TYPE'], ['NINCS', 'P-1', 404, 'LOCATION_NOT_FOUND'],
        ] as [$source, $code, $status, $error]) {
            $read = Browser::error($check($source, $code), $status, $error);
            $booking = Browser::error($write($b, '/api/assignments', ['source' => $source, 'item_code' => $code, 'target' => 'A']), $status, $error);
            Assert::same($booking, $read, "{$source} {$code}");
        }
        // Az N2 helyen valóban a P-2 áll, de ezen az adatlapon nem az a cikk.
        Browser::error($check('N2', 'P-2'), 409, 'WRONG_ITEM');
        $w->assertUnchanged($before, 'Az ellenőrzés vagy az elutasított kijelölés változást hagyott');
    });

    $suite->integration('A talált darabszám nulla is lehet: a mennyiség átkerül, leltárkérés készül; negatív nem', static function (World $w) use ($login, $write): void {
        [, $item] = $w->example();
        $task = $w->do('trouble_shooter', 'startTransfer', $item, 'B')->taskId;
        $b = $login($w, 'warehouse_worker');
        Browser::data($write($b, "/api/transfers/{$task}/pick-up", ['source' => 'A']));
        $confirm = ['source' => 'A', 'item_code' => 'P-1', 'target' => 'B', 'source_empty' => true];
        $before = $w->snapshot();
        foreach ([-1, '0', 1.5] as $found) {
            Browser::error($write($b, "/api/transfers/{$task}/confirm", ['found_quantity' => $found] + $confirm), 422, 'INVALID_INPUT');
        }
        $w->assertUnchanged($before, 'A hibás darabszám változást hagyott');
        $done = Browser::data($write($b, "/api/transfers/{$task}/confirm", ['found_quantity' => 0] + $confirm));
        Assert::same([true, [40, 30]], [$done['count_request_id'] !== null, $w->stock($item, 'B')]);
    });

    $suite->integration('A méretek felső határa 999 999, mezőnként', static function (World $w) use ($login, $dimensions): void {
        $item = $w->item($w->owner('T1'), 'P-1', measured: false);
        $b = $login($w, 'trouble_shooter');
        $url = "/api/items/{$item}/dimensions";
        $before = $w->snapshot();
        foreach (array_keys($dimensions()) as $field) {
            Browser::error($b->send('PUT', $url, [$field => 1_000_000, 'previous' => null] + $dimensions()), 422, 'INVALID_INPUT');
        }
        $w->assertUnchanged($before, 'A túl nagy méret változást hagyott');
        $largest = $dimensions(999_999, 999_999, 999_999, 999_999);
        Assert::same(['dimensions' => $largest], Browser::data($b->send('PUT', $url, ['previous' => null] + $largest)));
    });

    // ---------------------------------------------------------------- Párhuzamos kérések valódi folyamatokkal

    $suite->integration('AC-142 Egyidejű felvétel: a második megerősítés nélkül elutasítva, megerősítve naplózott átvétel', static function (World $w): void {
        [, $item] = $w->example();
        $task = $w->do('trouble_shooter', 'startTransfer', $item, 'B')->taskId;
        [$one, $two] = [$w->actorOf('warehouse_worker'), $w->actorOf('warehouse_worker')];
        $pickUp = static fn (bool $takeOver): Call => $w->call('warehouse_worker', 'pickUpTransfer', $task, 'A', $takeOver);
        [$first, $second] = $w->race($pickUp(false)->by($one), $pickUp(false)->by($two));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::TaskTaken);
        Assert::same([$one->userId, 0], [$w->task($task)['executor_id'], $w->count('audit_log', "action = 'transfer.take_over'")]);
        // Ketten vennék át egyszerre: mindkettő megerősítette, az utolsóé a feladat, és mindkét átvétel naplózott.
        [$first, $second] = $w->race($pickUp(true)->by($two), $pickUp(true)->by($three = $w->actorOf('warehouse_worker')));
        $first->assertSuccess();
        $second->assertSuccess();
        Assert::same([$three->userId, 2], [$w->task($task)['executor_id'], $w->count('audit_log', "action = 'transfer.take_over'")]);
    });

    $suite->integration('AC-142 Átvétellel egyidejű igazolás: a korábbi végrehajtóé elutasítva, újbóli felvétel után sikeres', static function (World $w): void {
        [, $item] = $w->example();
        $task = $w->do('trouble_shooter', 'startTransfer', $item, 'B')->taskId;
        $w->pickUp($task);
        $confirm = $w->call('warehouse_worker', 'confirmTransfer', $task, 'A', 'P-1', 'B', true);
        $takeOver = $w->call('warehouse_worker', 'pickUpTransfer', $task, 'A', true);
        [$first, $second] = $w->race($takeOver->by($w->actorOf('warehouse_worker')), $confirm);
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::TaskTaken);
        Assert::same([[40, 30], null], [$w->stock($item, 'A'), $w->stock($item, 'B')]);
        $w->run($takeOver->withNewRequestId());
        $w->run($confirm);
        Assert::same([40, 30], $w->stock($item, 'B'));
    });

    $suite->integration('AC-144 Egyidejű méretmentés: a második ütközést jelez, azonos értéknél siker', static function (World $w): void {
        $item = $w->item($w->owner('T1'), 'P-1', measured: false);
        $save = static fn (int $length, ?ItemDimensions $previous): Call
            => $w->call('trouble_shooter', 'recordDimensions', $item, new ItemDimensions($length, 1, 1, 1), $previous);
        [$first, $second] = $w->race($save(10, null), $save(20, null));
        $first->assertSuccess();
        $second->assertRefused(ErrorCode::ConcurrentChange);
        Assert::same([[10], 1], [$w->column('SELECT length_mm FROM items'), $w->count('audit_log', "action = 'item.record_dimensions'")]);
        $previous = new ItemDimensions(10, 1, 1, 1);
        [$first, $second] = $w->race($save(30, $previous), $save(30, $previous));
        $first->assertSuccess();
        $second->assertSuccess();
        Assert::same([[30], 2], [$w->column('SELECT length_mm FROM items'), $w->count('audit_log', "action = 'item.record_dimensions'")]);
    });

    // ---------------------------------------------------------------- Hozzáférés

    /** Minden írás helyes törzse, a request_id nélkül. */
    $body = ['source' => 'A', 'item_code' => 'P-1', 'quantity' => 1, 'target' => 'B', 'location' => 'B', 'package_id' => 999_999_999, 'source_empty' => true, 'previous' => null]
        + $dimensions();
    /** Az útvonal a megadott rekordokkal és a kötelező paraméterekkel. */
    $urlOf = static function (Route $route, array $ids): string {
        $url = str_replace('{id}', (string) ($ids[explode('/', $route->pattern)[2]] ?? 0), $route->pattern);

        return $route->method === 'GET' ? "{$url}?barcode=A&source=A&code=P-1" : $url;
    };

    $suite->integration('AC-117 Minden végpont és oldal a szükséges jog nélkül 403, változás nélkül', static function (World $w) use ($login, $routes, $body, $urlOf): void {
        [$owner, $item] = $w->example();
        $report = $w->reportNoFit();
        $ids = ['items' => $item, 'new-parts' => $item, 'no-fit-reports' => $report, 'transfers' => 1];
        $worker = ['warehouse_worker'];
        $dock = ['warehouse_worker', 'trouble_shooter', 'warehouse_manager', 'admin'];
        $shooter = ['trouble_shooter'];
        $chief = ['trouble_shooter', 'warehouse_manager'];
        $all = ['warehouse_worker', 'trouble_shooter', 'warehouse_manager'];
        $expected = [
            'GET /api/stock/location' => $dock, 'GET /api/putaway/target' => $dock, 'GET /api/locations/free' => $chief,
            'GET /api/new-parts' => $shooter, 'GET /api/new-parts/{id}' => $shooter, 'GET /api/new-parts/{id}/item' => $shooter,
            'GET /api/no-fit-reports' => $dock, 'GET /api/no-fit-reports/{id}' => $dock,
            'GET /api/transfers' => $all, 'GET /api/transfers/{id}' => $all, 'GET /api/transfers/{id}/item' => $worker,
            'POST /api/putaways' => $dock, 'POST /api/no-fit-reports' => $dock, 'POST /api/no-fit-reports/{id}/cancel' => $dock,
            'POST /api/no-fit-reports/{id}/resolve' => $shooter, 'PUT /api/items/{id}/dimensions' => $shooter,
            'POST /api/assignments' => $shooter, 'POST /api/transfers' => $chief,
            'POST /api/transfers/{id}/pick-up' => $worker, 'POST /api/transfers/{id}/confirm' => $worker,
            'POST /api/transfers/{id}/change-target' => $chief, 'POST /api/transfers/{id}/previous-target-empty' => $worker,
            'POST /api/transfers/{id}/cancel' => $chief,
        ];
        $pages = [
            '/m/putaway' => $dock, '/m/no-fit' => $dock, '/m/no-fit/{id}' => $dock, '/m/new-parts' => $shooter, '/m/new-parts/{id}' => $shooter,
            '/m/transfers' => $all, '/m/transfers/new' => $chief, '/m/transfers/{id}' => $all,
        ];
        $names = array_map(static fn (Route $r): string => "{$r->method} {$r->pattern}", $routes($w));
        Assert::same([], [...array_diff($names, array_keys($expected)), ...array_diff(array_keys($expected), $names)], 'Végpontok');
        foreach ($w->column('SELECT code FROM roles') as $role) {
            $b = $login($w, $role, $owner);
            $before = $w->snapshot();
            foreach ($routes($w) as $route) {
                $name = "{$route->method} {$route->pattern}";
                if (in_array($role, $expected[$name], true)) {
                    // A megengedett írás itt szándékosan azonosító nélküli: a jogon túljut, de nem könyvel.
                    if ($route->method === 'GET') {
                        Assert::true(in_array($b->get($urlOf($route, $ids))->status, [200, 404, 409], true), "{$role}: {$name}");
                    } elseif ($route->method === 'POST') {
                        Browser::error($b->post($urlOf($route, $ids), $body), 422, 'INVALID_INPUT');
                    }
                    continue;
                }
                Browser::error($b->send($route->method, $urlOf($route, $ids), ['request_id' => Call::newRequestId()->value, 'item_id' => $item] + $body), 403, 'FORBIDDEN');
            }
            foreach ($pages as $path => $roles) {
                if (!in_array($role, $roles, true)) {
                    Assert::same(403, $b->get(str_replace('{id}', '1', $path))->status, "{$role}: {$path}");
                }
            }
            $w->assertUnchanged($before, "{$role}: a tiltott kérés változást hagyott");
        }
    });

    $suite->integration('A jogok olvasási jog nélkül nem elegendők, és a rendezéshez mindkét jog kell', static function (World $w) use ($login, $write): void {
        $w->example();
        $report = $w->reportNoFit();
        $b = $login($w, 'trouble_shooter');
        $without = static function (string $code, callable $check) use ($w): void {
            $where = "role_id = (SELECT id FROM roles WHERE code = 'trouble_shooter') AND permission_id = (SELECT id FROM permissions WHERE code = '{$code}')";
            $w->sql("DELETE FROM role_permissions WHERE {$where}");
            try {
                $check();
            } finally {
                $w->sql("INSERT INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'trouble_shooter' AND p.code = '{$code}'");
            }
        };
        $without('stock.view_all', static function () use ($b): void {
            foreach (['stock/location?barcode=A', 'putaway/target?source=A&code=P-1', 'locations/free', 'new-parts', 'no-fit-reports', 'transfers'] as $path) {
                Browser::error($b->get("/api/{$path}"), 403, 'FORBIDDEN');
            }
        });
        foreach (['transfer.start', 'putaway.resolve'] as $code) {
            $without($code, static fn () => Browser::error($write($b, "/api/no-fit-reports/{$report}/resolve", ['target' => 'B']), 403, 'FORBIDDEN'));
        }
        Browser::data($write($b, "/api/no-fit-reports/{$report}/resolve", ['target' => 'B']));
    });

    $suite->integration('A request_id nélküli írás 422, változás nélkül; a méretmentés nem kér azonosítót', static function (World $w) use ($login, $routes, $body, $urlOf): void {
        [, $item] = $w->example();
        $report = $w->reportNoFit();
        $browsers = [$login($w, 'warehouse_worker'), $login($w, 'trouble_shooter')];
        $before = $w->snapshot();
        $checked = 0;
        foreach ($routes($w) as $route) {
            if ($route->method !== 'POST') {
                continue;
            }
            $b = $route->access->permissions === [Permission::TransferConfirm] ? $browsers[0] : $browsers[1];
            foreach ([[], ['request_id' => 5], ['request_id' => 'nem-uuid']] as $id) {
                $error = Browser::error($b->post($urlOf($route, ['no-fit-reports' => $report, 'transfers' => 1]), $id + ['item_id' => $item] + $body), 422, 'INVALID_INPUT');
                Assert::same('request_id', $error['details']['field'], $route->pattern);
            }
            $checked++;
        }
        Assert::same(11, $checked, 'Írások száma');
        $w->assertUnchanged($before, 'Az elutasított kérés változást hagyott');
    });

    $suite->integration('AC-117 Idegen és nem létező rekord válasza azonos 404, és idegen áru jelenlétére semmi nem utal', static function (World $w) use ($login, $write, $routes, $body, $urlOf, $withLimitedUser): void {
        $withLimitedUser($w, static function () use ($w, $login, $write, $routes, $body, $urlOf): void {
            // T1 áruja az example() szerint: A standard hely, kipakolásra váró kolli nyitott jelzéssel; P-3 áthelyezés alatt.
            [$foreign, $foreignItem] = $w->example();
            $w->location('D');
            $moving = $w->stocked($foreign, 'P-3', 'A3', 7);
            $task = $w->do('trouble_shooter', 'startTransfer', $moving, 'D')->taskId;
            $report = $w->reportNoFit();
            $w->atNewPart($foreign, $w->item($foreign, 'P-4'), 'N-IDEGEN', 5);

            $owner = $w->owner('T2');
            $own = $w->item($owner, 'P-1');
            $w->location('N', 'NEW_PART');
            $w->atNewPart($owner, $own, 'N9', 5);
            $b = $login($w, 'owner_user', $owner);
            $before = $w->snapshot();
            $kinds = [
                'new-parts' => [$foreignItem, 'ITEM_NOT_FOUND'], 'items' => [$foreignItem, 'ITEM_NOT_FOUND'],
                'no-fit-reports' => [$report, 'REPORT_NOT_FOUND'], 'transfers' => [$task, 'TASK_NOT_FOUND'],
            ];
            $checked = 0;
            foreach ($routes($w) as $route) {
                if (!str_contains($route->pattern, '{id}')) {
                    continue;
                }
                $kind = explode('/', $route->pattern)[2];
                $answers = array_map(static fn (int $id): array => Browser::error(
                    $b->send($route->method, $urlOf($route, [$kind => $id]), ['request_id' => Call::newRequestId()->value, 'target' => 'B'] + $body),
                    404,
                    $kinds[$kind][1],
                ), [$kinds[$kind][0], 999_999_999]);
                Assert::same($answers[1], $answers[0], "{$route->method} {$route->pattern}");
                $checked++;
            }
            Assert::same(13, $checked, 'Azonosítós végpontok');
            // Idegen hely, akár forrás, akár cél: mint a nem létező.
            foreach (['A', 'N-IDEGEN', 'NINCS'] as $code) {
                $errors[] = Browser::error($b->get("/api/stock/location?barcode={$code}"), 404, 'LOCATION_NOT_FOUND');
                $errors[] = Browser::error($b->get("/api/putaway/target?source={$code}&code=P-1"), 404, 'LOCATION_NOT_FOUND');
                $errors[] = Browser::error($write($b, '/api/putaways', ['source' => $code] + $body), 404, 'LOCATION_NOT_FOUND');
                $errors[] = Browser::error($write($b, '/api/putaways', ['source' => 'N9', 'target' => $code] + $body), 404, 'LOCATION_NOT_FOUND');
                $errors[] = Browser::error($write($b, '/api/assignments', ['source' => $code] + $body), 404, 'LOCATION_NOT_FOUND');
            }
            Assert::same(1, count(array_unique($errors, SORT_REGULAR)), 'Az idegen és a nem létező hely válasza azonos.');
            $answers = array_map(
                static fn (int $id): array => Browser::error($write($b, '/api/no-fit-reports', ['package_id' => $id] + $body), 404, 'PACKAGE_NOT_FOUND'),
                [$w->openPackage, 999_999_999],
            );
            Assert::same($answers[1], $answers[0], 'Idegen kolli jelzése');
            // A közös átvételi zónán idegen kolli áll, a hely mégis üresnek látszik.
            Assert::same([null, []], array_values(array_intersect_key(Browser::data($b->get("/api/stock/location?barcode={$w->zone()}")), ['assigned_item' => 1, 'stock' => 1])));
            Browser::error($write($b, '/api/transfers', ['item_id' => $foreignItem, 'target' => 'B']), 404, 'ITEM_NOT_FOUND');

            Assert::same([[], [], [$own]], [
                Browser::data($b->get('/api/no-fit-reports'))['reports'],
                Browser::data($b->get('/api/transfers'))['transfers'],
                array_column(Browser::data($b->get('/api/new-parts'))['items'], 'item_id'),
            ]);
            // A D üres, de idegen áthelyezés célja: a tartalma üresnek látszik, és nem ajánlott hely.
            $shown = Browser::data($b->get('/api/stock/location?barcode=D'));
            Assert::same([null, []], [$shown['assigned_item'], $shown['stock']]);
            Assert::same(['B', 'C'], Browser::data($b->get('/api/locations/free'))['locations']);
            $target = Browser::data($b->get('/api/putaway/target?source=N9&code=P-1'));
            Assert::same([$own, null, 'ITEM_HAS_NO_LOCATION'], [$target['item_id'], $target['target'], $target['obstacle']['code']]);
            $w->assertUnchanged($before, 'Az elutasított kérés vagy az olvasás változást hagyott');
        });
    });

    // ---------------------------------------------------------------- Teljesítmény és oldalak

    $suite->integration('A lekérdezések száma nem nő a sorok számával', static function (World $w) use ($login): void {
        [$owner] = $w->example();
        $w->atNewPart($owner, $w->item($owner, 'P-2'), 'N-0', 1);
        $w->reportNoFit();
        $moving = $w->stocked($owner, 'P-3', 'S-0', 1);
        $w->location('F-0');
        $w->do('trouble_shooter', 'startTransfer', $moving, 'F-0');
        $b = $login($w, 'trouble_shooter');
        $new = $w->column("SELECT id FROM items WHERE item_number = 'P-2'")[0];
        $urls = [
            '/api/stock/location?barcode=A', '/api/new-parts', "/api/new-parts/{$new}/item?source=N-0&code=P-2", '/api/no-fit-reports', '/api/transfers',
            '/api/locations/free', '/api/putaway/target?source=N-0&code=P-2',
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
        for ($i = 1; $i <= 8; $i++) {
            $w->atNewPart($owner, $w->item($owner, "U-{$i}"), "N-{$i}", 1);
            $item = $w->stocked($owner, "M-{$i}", "S-{$i}", 1);
            $w->location("F-{$i}");
            $w->do('trouble_shooter', 'startTransfer', $item, "F-{$i}");
            $item = $w->stocked($owner, "J-{$i}", "SJ-{$i}", 1);
            $w->do('warehouse_worker', 'reportNoFit', $w->package($owner, [[$item, 2]]), "J-{$i}", 2);
        }
        Assert::same($few, $measure());
        Assert::true(max($few) <= 16, 'Túl sok lekérdezés: ' . json_encode($few));
    });

    $suite->integration('Az oldalak csak keretek: nem létező azonosítónál is megjelennek, adat nélkül', static function (World $w) use ($login): void {
        $w->example();
        $w->reportNoFit();
        $browsers = [$login($w, 'trouble_shooter'), $login($w, 'warehouse_manager')];
        foreach (['/m/putaway', '/m/no-fit', '/m/no-fit/98765', '/m/new-parts', '/m/new-parts/98765', '/m/transfers', '/m/transfers/new', '/m/transfers/98765'] as $path) {
            $response = $browsers[0]->get($path);
            Assert::same(200, $response->status, $path);
            Assert::notContains('T1 Kitalált', $response->body, $path);
            Assert::notContains('P-1', $response->body, $path);
            str_contains($path, '98765') && Assert::contains('98765', $response->body, "{$path}: azonosító");
        }
        Assert::same(200, $browsers[1]->get('/m/transfers/new')->status);
    });
};
