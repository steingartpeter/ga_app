<?php

declare(strict_types=1);

use App\Domain\Item\ItemDimensions;
use App\Domain\Item\ItemStatus;
use App\Domain\Shared\DomainException;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\AssertionFailed;
use Tests\Support\SkipTest;
use Tests\Support\Suite;
use Tests\Support\World;

return static function (Suite $suite): void {
    foreach ([11, 22, 33] as $seed) {
        $suite->integration("AC-36 Véletlen műveletsor minden lépése után teljesülnek az invariánsok (mag: {$seed})", static function (World $w) use ($seed): void {
            $random = new Random\Randomizer(new Random\Engine\Mt19937($seed));
            $pick = static fn (array $from): mixed => $from[$random->getInt(0, count($from) - 1)];
            $n = static fn (): int => $random->getInt(1, 12);
            $items = $codes = [];
            foreach (['T1', 'T2'] as $code) {
                $owner = $w->owner($code);
                foreach (['P-1', 'P-2'] as $number) {
                    $items[$w->item($owner, $number)] = $owner;
                }
            }
            foreach (['RECEIVING' => 3, 'NEW_PART' => 3, 'STORAGE' => 6, 'BLOCKED' => 2] as $type => $count) {
                for ($i = 1; $i <= $count; $i++) {
                    $w->location($codes[$type][] = "{$type}-{$i}", $type);
                }
            }
            $barcode = static fn (int $id): string => array_search($id, $w->locations, true);
            $item = static fn (): int => $pick(array_keys($items));
            $storage = static fn (): string => $pick($codes['STORAGE']);
            $newPart = static fn (): string => $pick($codes['NEW_PART']);
            $blockedStatus = static fn (): StockStatus => $pick([StockStatus::Damaged, StockStatus::OnHold]);
            // Létező készletsor, hogy a lépések nagy része elvben végrehajtható legyen: hely, cikk, állapot, standard hely.
            $stock = static function (string $type) use ($w, $pick, $codes): array {
                $rows = $w->rows(
                    'SELECT l.barcode, i.item_number, s.stock_status, h.barcode AS home FROM stock s
                     JOIN locations l ON l.id = s.location_id JOIN items i ON i.id = s.item_id
                     LEFT JOIN location_assignments a ON a.item_id = s.item_id
                     LEFT JOIN locations h ON h.id = a.location_id WHERE s.location_type = ? ORDER BY s.id',
                    [$type],
                );
                $row = $rows === [] ? [$codes[$type][0], 'P-1', 'AVAILABLE', null] : array_values($pick($rows));

                return [$row[0], $row[1], StockStatus::from($row[2]), $row[3]];
            };
            $task = static function (string ...$types) use ($w, $pick, $item): array {
                $tasks = $w->rows(
                    "SELECT * FROM transfer_tasks WHERE status IN ('PENDING', 'IN_PROGRESS')
                     AND FIND_IN_SET(task_type, ?) ORDER BY id",
                    [implode(',', $types)],
                );

                return $tasks !== [] ? $pick($tasks) : [
                    'id' => 0, 'item_id' => $item(), 'previous_target_location_id' => null,
                    'outstanding_location_id' => null,
                    'source_location_id' => $w->locations['STORAGE-1'], 'target_location_id' => $w->locations['STORAGE-2'],
                ];
            };
            $report = static fn (): int => $pick(
                $w->column("SELECT id FROM no_fit_reports WHERE status = 'OPEN' ORDER BY id") ?: [0],
            );

            $steps = [
                'receive' => static fn () => $w->receive(
                    $items[$i = $item()], $i, $pick($codes['RECEIVING']), 3 * $n(),
                    $pick([StockStatus::Available, StockStatus::Available, StockStatus::Damaged]), (bool) $random->getInt(0, 1),
                ),
                'putAway' => static function () use ($w, $stock, $pick, $newPart, $n): void {
                    [$from, $number, , $home] = $stock($pick(['RECEIVING', 'NEW_PART']));
                    $w->do('warehouse_worker', 'putAway', $from, $number, $n(), $home ?? $newPart());
                },
                'putAwayAnywhere' => static fn () => $w->do(
                    'warehouse_worker', 'putAway', $pick($codes['RECEIVING']), $pick(['P-1', 'P-2']), $n(),
                    $pick([$storage(), $newPart()]),
                ),
                'assignStandardLocation' => static function () use ($w, $stock, $storage): void {
                    [$from, $number] = $stock('NEW_PART');
                    $w->do('trouble_shooter', 'assignStandardLocation', $from, $number, $storage());
                },
                'recordDimensions' => static fn () => $w->do(
                    'trouble_shooter', 'recordDimensions', $item(), new ItemDimensions($n(), $n(), $n(), $n()),
                ),
                'reportNoFit' => static function () use ($w, $stock, $n): void {
                    [$from, $number] = $stock('RECEIVING');
                    $w->do('warehouse_worker', 'reportNoFit', $from, $number, $n());
                },
                'cancelNoFitReport' => static fn () => $w->do('trouble_shooter', 'cancelNoFitReport', $report()),
                'resolveNoFit' => static fn () => $w->do('trouble_shooter', 'resolveNoFit', $report(), $storage()),
                'startTransfer' => static fn () => $w->do('warehouse_manager', 'startTransfer', $item(), $storage()),
                'pickUpTransfer' => static function () use ($w, $task, $barcode): void {
                    $t = $task('FULL');
                    $w->pickUp($t['id'], $barcode($t['source_location_id']));
                },
                'changeTransferTarget' => static fn () => $w->do(
                    'warehouse_manager', 'changeTransferTarget', $task('FULL')['id'], $storage(),
                ),
                'confirmPreviousTargetEmpty' => static function () use ($w, $task, $barcode): void {
                    $t = $task('FULL');
                    $previous = $barcode($t['previous_target_location_id'] ?? $t['target_location_id']);
                    $w->do('warehouse_worker', 'confirmPreviousTargetEmpty', $t['id'], $previous);
                },
                'confirmTransfer' => static function () use ($w, $task, $barcode, $pick, $n): void {
                    $t = $task('FULL');
                    $number = $w->column('SELECT item_number FROM items WHERE id = ?', [$t['item_id']])[0];
                    $w->do(
                        'warehouse_worker', 'confirmTransfer', $t['id'], $barcode($t['source_location_id']), $number,
                        $barcode($t['target_location_id']), true, $pick([null, $n()]),
                    );
                },
                'cancelTransfer' => static function () use ($w, $task, $barcode): void {
                    $t = $task('FULL');
                    $w->do(
                        'warehouse_manager', 'cancelTransfer', $t['id'], $barcode($t['source_location_id']),
                        $t['outstanding_location_id'] === null ? null : $barcode($t['outstanding_location_id']),
                    );
                },
                'startBlock' => static function () use ($w, $stock, $pick, $codes, $blockedStatus, $n): void {
                    [$from, $number, $status] = $stock($pick(['STORAGE', 'RECEIVING', 'NEW_PART']));
                    $w->do('trouble_shooter', 'startBlock', $from, $number, $status, $n(), $pick($codes['BLOCKED']), $blockedStatus());
                },
                'confirmBlock' => static function () use ($w, $task, $barcode): void {
                    $t = $task('BLOCK');
                    $w->do('warehouse_worker', 'confirmBlock', $t['id'], $barcode($t['target_location_id']));
                },
                'startUnblock' => static function () use ($w, $stock, $newPart, $n): void {
                    [$from, $number, $status, $home] = $stock('BLOCKED');
                    $w->do('trouble_shooter', 'startUnblock', $from, $number, $status, $n(), $home === null ? $newPart() : null);
                },
                'confirmUnblock' => static function () use ($w, $task, $barcode): void {
                    $t = $task('UNBLOCK');
                    $w->do('warehouse_worker', 'confirmUnblock', $t['id'], $barcode($t['target_location_id']));
                },
                'cancelBlocking' => static fn () => $w->do(
                    'trouble_shooter', 'cancelBlocking', $task('BLOCK', 'UNBLOCK')['id'],
                ),
                'scrap' => static function () use ($w, $stock, $n): void {
                    [$from, $number, $status] = $stock('BLOCKED');
                    $w->do('warehouse_manager', 'scrap', $from, $number, $status, $n(), 'Próba');
                },
                'reserve' => static fn () => $w->run($w->reserveCall($items[$i = $item()], $i, $n())),
                'releaseReservation' => static fn () => $w->run($w->releaseCall($items[$i = $item()], $i, $n())),
                'changeStatus' => static fn () => $w->do('admin', 'changeStatus', $item(), $pick([
                    ItemStatus::Active, ItemStatus::Active, ItemStatus::Active, ItemStatus::PhasingOut, ItemStatus::Discontinued,
                ])),
                'releaseAssignment' => static fn () => $w->do(
                    'trouble_shooter', 'releaseAssignment', $i = $item(), $w->assignedTo($i) ?? $storage(), true,
                ),
            ];
            $succeeded = array_fill_keys(array_keys($steps), 0);
            $history = [];
            for ($step = 0; $step < 1500; $step++) {
                $name = $pick(array_keys($steps));
                try {
                    $steps[$name]();
                    $succeeded[$name]++;
                    $history[] = $name;
                } catch (DomainException) {
                    continue; // Az üzleti elutasítás várható; minden más hiba a tesztet buktatja.
                }
                try {
                    $w->assertInvariants();
                } catch (AssertionFailed $e) {
                    throw new AssertionFailed($e->getMessage() . "\n  utolsó lépések: " . implode(', ', array_slice($history, -10)));
                }
            }
            // Kivezetés véletlenül ritkán teljesülhet; ezt külön tesztek fedik le. Minden más művelet legyen sikeres.
            unset($succeeded['releaseAssignment'], $succeeded['confirmPreviousTargetEmpty']);
            Assert::true(min($succeeded) > 0, 'Volt sosem sikeres művelet: ' . json_encode($succeeded));
        });
    }

    $rejected = static function (World $w, int $error, string $sql): void {
        $e = Assert::throws(PDOException::class, static fn (): null => $w->sql($sql));
        Assert::same($error, $e->errorInfo[1], $e->getMessage());
    };

    $suite->integration('AC-04 Készlettel, összerendeléssel vagy nyitott feladattal bíró hely típusa nem módosítható (adatbázis)', static function (World $w) use ($rejected): void {
        [, $item] = $w->example();
        $w->do('warehouse_manager', 'startTransfer', $item, 'B');
        foreach (['A' => 'készlet és összerendelés', 'R' => 'készlet', 'B' => 'nyitott feladat célja'] as $barcode => $_) {
            $rejected($w, 1451, "UPDATE locations SET type = 'PACKING' WHERE barcode = '{$barcode}'");
        }
    });

    $suite->integration('AC-04 Készlettel vagy összerendeléssel bíró hely nem inaktiválható (adatbázis)', static function (World $w) use ($rejected): void {
        $w->example();
        foreach (['A', 'R'] as $barcode) {
            $rejected($w, 3819, "UPDATE locations SET status = 'INACTIVE' WHERE barcode = '{$barcode}'");
        }
    });

    $suite->integration('AC-36 Negatív készletet és túlfoglalást az adatbázis is elutasít', static function (World $w) use ($rejected): void {
        [, $item] = $w->example();
        $rejected($w, 3819, "UPDATE stock SET quantity = -1, reserved_quantity = 0 WHERE item_id = {$item}");
        $rejected($w, 3819, "UPDATE stock SET reserved_quantity = quantity + 1 WHERE item_id = {$item}");
        $rejected($w, 3819, "UPDATE stock SET reserved_quantity = -1 WHERE item_id = {$item}");
    });

    $suite->integration('Második összerendelést cikkre és helyre is egyedi kulcs tilt (3.5)', static function (World $w) use ($rejected): void {
        [$owner, $item] = $w->example();
        $second = $w->item($owner, 'P-2');
        $user = $w->userId();
        $w->sql("UPDATE locations SET owner_id = {$owner} WHERE barcode = 'B'");
        $insert = 'INSERT INTO location_assignments (owner_id, item_id, location_id, created_by) VALUES ';
        $rejected($w, 1062, "{$insert} ({$owner}, {$item}, {$w->locations['B']}, {$user})");
        $rejected($w, 1062, "{$insert} ({$owner}, {$second}, {$w->locations['A']}, {$user})");
        $w->sql("UPDATE locations SET owner_id = NULL WHERE barcode = 'B'");
    });

    $suite->integration('A naplótáblák az alkalmazás felhasználójával nem módosíthatók és nem törölhetők', static function (World $w): void {
        foreach (['stock_operations', 'stock_movements', 'audit_log'] as $table) {
            foreach (["UPDATE {$table} SET id = id WHERE 1 = 0", "DELETE FROM {$table} WHERE 1 = 0"] as $sql) {
                try {
                    $w->environment->app->exec($sql);
                } catch (PDOException $e) {
                    Assert::same(1142, $e->errorInfo[1], $e->getMessage());
                    continue;
                }
                throw new SkipTest('A tesztkapcsolat felhasználójának teljes joga van; korlátozott felhasználóval kell futtatni.');
            }
        }
    });

    $suite->integration('A felhasználónév és a felhasználó az alkalmazás felhasználójával nem írható át és nem törölhető', static function (World $w): void {
        foreach (['UPDATE users SET username = username WHERE 1 = 0' => 1143, 'DELETE FROM users WHERE 1 = 0' => 1142] as $sql => $code) {
            try {
                $w->environment->app->exec($sql);
            } catch (PDOException $e) {
                Assert::same($code, $e->errorInfo[1], $e->getMessage());
                continue;
            }
            throw new SkipTest('A tesztkapcsolat felhasználójának teljes joga van; korlátozott felhasználóval kell futtatni.');
        }
    });

    foreach ([
        'AC-03, AC-18 HTTP 404 és 403 válasz, CSRF-token' => 'A betárolásnak és az áthelyezésnek még nincs HTTP-végpontja; az átvételét a ReceivingApiTest, a kivétel típusát a service-tesztek ellenőrzik.',
        'AC-04 Nyitott feladat célhelyének inaktiválása, tárhelykezelés' => 'Nincs tárhelykezelő szolgáltatás, és ezt az adatbázis sem tiltja.',
        'AC-11, AC-15, AC-35 Szedés indításának tiltása, megkezdett szedés befejezése' => 'Nincs komissiózási modul.',
        'AC-11, AC-15 Leltár indításának tiltása' => 'Nincs leltármodul.',
        'AC-22 A szedési feladat új helyre mutat és végrehajtható' => 'Nincs komissiózási modul; csak a csatlakozási pont hívása tesztelt.',
    ] as $name => $reason) {
        $suite->unit($name, static fn () => throw new SkipTest($reason));
    }
};
