<?php

declare(strict_types=1);

use App\Domain\Inbound\ManualPackage;
use App\Domain\Item\ItemStatus;
use App\Domain\Shared\DomainException;
use App\Domain\Stock\StockStatus;
use Tests\Support\Assert;
use Tests\Support\AssertionFailed;
use Tests\Support\Suite;
use Tests\Support\World;

/* AC-77: a beérkeztetés és a készletmozgások véletlen sorozata; minden sikeres lépés után minden invariáns teljesül. */
return static function (Suite $suite): void {
    foreach ([41, 52, 63] as $seed) {
        $suite->integration("AC-77 Véletlen beérkeztetési műveletsor minden lépése után teljesülnek az invariánsok (mag: {$seed})", static function (World $w) use ($seed): void {
            $random = new Random\Randomizer(new Random\Engine\Mt19937($seed));
            $pick = static fn (array $from): mixed => $from[$random->getInt(0, count($from) - 1)];
            $n = static fn (): int => $random->getInt(1, 12);
            $chance = static fn (int $percent): bool => $random->getInt(1, 100) <= $percent;
            $items = [];
            foreach (['T1', 'T2'] as $code) {
                $owner = $w->owner($code);
                foreach (['P-1', 'P-2'] as $number) {
                    $items[$owner][] = $w->item($owner, $number);
                }
            }
            $owners = array_keys($items);
            foreach (['R1' => 'RECEIVING', 'R2' => 'RECEIVING', 'R3' => 'RECEIVING', 'R4' => 'RECEIVING', 'N1' => 'NEW_PART',
                'N2' => 'NEW_PART', 'S1' => 'STORAGE', 'S2' => 'STORAGE', 'S3' => 'STORAGE', 'S4' => 'STORAGE', 'S5' => 'STORAGE',
                'Z1' => 'BLOCKED', 'Z2' => 'BLOCKED'] as $barcode => $type) {
                $w->location($barcode, $type);
            }
            $any = static fn (string $sql): int => $pick($w->column($sql) ?: [0]);
            $notice = static fn (string $status): int => $any("SELECT id FROM inbound_notices WHERE status = '{$status}' ORDER BY id");
            $package = static fn (string $status): int => $any(
                "SELECT p.id FROM inbound_packages p JOIN inbound_notices n ON n.id = p.notice_id
                 WHERE p.status = '{$status}' AND n.status IN ('ANNOUNCED', 'RECEIVING') ORDER BY p.id",
            );
            $shipment = static fn (string $status): int => $any(
                "SELECT DISTINCT shipment_id FROM inbound_notices WHERE status = '{$status}' ORDER BY shipment_id",
            );
            /** Létező készletsor: hely, cikkszám, állapot, standard hely. */
            $stock = static function (string $type) use ($w, $pick): array {
                $rows = $w->rows(
                    'SELECT l.barcode, i.item_number, s.stock_status, h.barcode AS home FROM stock s
                     JOIN locations l ON l.id = s.location_id JOIN items i ON i.id = s.item_id
                     LEFT JOIN location_assignments a ON a.item_id = s.item_id
                     LEFT JOIN locations h ON h.id = a.location_id WHERE s.location_type = ? ORDER BY s.id',
                    [$type],
                );

                return $rows === [] ? ['R1', 'P-1', 'AVAILABLE', null] : array_values($pick($rows));
            };
            $serial = 0;

            $steps = [
                'advise' => static function () use ($w, $pick, $owners, $items, $n, $random): void {
                    $owner = $pick($owners);
                    $lines = [];
                    for ($i = $random->getInt(1, 4); $i > 0; $i--) {
                        $lines[] = [$pick($items[$owner]), $n()];
                    }
                    $w->package($owner, $lines, arrived: false);
                },
                'arrivePackage' => static function () use ($w, $package): void {
                    $id = $package('EXPECTED');
                    $row = $w->rows(
                        'SELECT n.shipment_id, p.package_number FROM inbound_packages p JOIN inbound_notices n ON n.id = p.notice_id
                         WHERE p.id = ?',
                        [$id],
                    )[0] ?? ['shipment_id' => 0, 'package_number' => 'X'];
                    $w->do('warehouse_worker', 'arrivePackage', $row['shipment_id'], $row['package_number']);
                },
                'undoArrival' => static fn () => $w->do('warehouse_worker', 'undoArrival', $package('ARRIVED')),
                'receive' => static function () use ($w, $package, $pick, $n, $chance): void {
                    $w->do(
                        'warehouse_worker', 'receive', $package('ARRIVED'), $pick(['P-1', 'P-2']), $pick(['R1', 'R2', 'R3', 'R4']), $n(),
                        $chance(20) ? StockStatus::Damaged : StockStatus::Available, $chance(50),
                    );
                },
                'correctReceipt' => static function () use ($w, $any, $random, $pick, $chance): void {
                    $id = $any(
                        "SELECT r.id FROM inbound_receipts r JOIN inbound_packages p ON p.id = r.package_id
                         JOIN inbound_notices n ON n.id = p.notice_id
                         WHERE r.status = 'VALID' AND n.status IN ('RECEIVING', 'DISCREPANCY') ORDER BY r.id",
                    );
                    $quantity = $w->column('SELECT quantity FROM inbound_receipts WHERE id = ?', [$id])[0] ?? 1;
                    $w->do(
                        'trouble_shooter', 'correctReceipt', $id, $chance(30) ? 0 : $random->getInt(0, $quantity), 'Próba',
                        $chance(50) ? $pick(['N1', 'N2', 'Z1', 'S1', 'S2']) : null,
                    );
                },
                'createManualShipment' => static function () use ($w, $pick, $owners, &$serial, $chance, $notice): void {
                    $owner = $pick($owners);
                    $serial++;
                    $original = $chance(30) ? $notice($pick(['CLOSED', 'CANCELLED'])) : null;
                    $w->do(
                        'trouble_shooter', 'createManualShipment', $owner, "KEZI-{$serial}",
                        [new ManualPackage('K', [$pick(['P-1', 'P-2'])], $original === null ? "KSZ-{$serial}" : null)], $original,
                    );
                },
                'addPackage' => static function () use ($w, $notice, $pick, &$serial): void {
                    $number = 'P' . ++$serial;
                    $w->do('trouble_shooter', 'addPackage', $notice($pick(['ANNOUNCED', 'RECEIVING'])), new ManualPackage($number, ['P-1']));
                },
                'addLine' => static fn () => $w->do(
                    'trouble_shooter', 'addLine', $package($pick(['EXPECTED', 'ARRIVED'])), $pick(['P-1', 'P-2']),
                ),
                'reportUnknownGoods' => static fn () => $chance(30) && $w->do(
                    'warehouse_worker', 'reportUnknownGoods', $notice('RECEIVING'), 'Doboz', $n(),
                ),
                'resolveUnknownGoods' => static fn () => $w->do(
                    'trouble_shooter', 'resolveUnknownGoods',
                    $any("SELECT id FROM inbound_unknown_goods WHERE status = 'OPEN' ORDER BY id"), 'Visszavitték',
                ),
                'finishReceiving' => static fn () => $w->do('warehouse_worker', 'finishReceiving', $shipment('RECEIVING')),
                'reopen' => static fn () => $w->do('warehouse_manager', 'reopen', $notice('DISCREPANCY')),
                'closeDiscrepancy' => static fn () => $w->do('warehouse_manager', 'closeDiscrepancy', $notice('DISCREPANCY'), 'Próba'),
                'cancelManualNotice' => static fn () => $w->do('warehouse_manager', 'cancelManualNotice', $notice('RECEIVING'), 'Próba'),
                'closeNotArrived' => static fn () => $chance(20) && $w->do('warehouse_manager', 'closeNotArrived', $shipment('ANNOUNCED'), 'Próba'),
                'cancelShipment' => static fn () => $chance(20) && $w->do('warehouse_manager', 'cancelShipment', $shipment('ANNOUNCED'), 'Próba'),
                'putAway' => static function () use ($w, $stock, $pick, $n): void {
                    [$from, $number, , $home] = $stock($pick(['RECEIVING', 'NEW_PART']));
                    $w->do('warehouse_worker', 'putAway', $from, $number, $n(), $home ?? $pick(['N1', 'N2']));
                },
                'assignStandardLocation' => static function () use ($w, $stock, $pick): void {
                    [$from, $number] = $stock('NEW_PART');
                    $w->do('trouble_shooter', 'assignStandardLocation', $from, $number, $pick(['S1', 'S2', 'S3', 'S4', 'S5']));
                },
                'startBlock' => static function () use ($w, $stock, $n, $pick): void {
                    [$from, $number, $status] = $stock('RECEIVING');
                    $w->do('trouble_shooter', 'startBlock', $from, $number, StockStatus::from($status), $n(), $pick(['Z1', 'Z2']), StockStatus::Damaged);
                },
                'cancelBlocking' => static fn () => $w->do(
                    'trouble_shooter', 'cancelBlocking',
                    $any("SELECT id FROM transfer_tasks WHERE task_type = 'BLOCK' AND status = 'PENDING' ORDER BY id"),
                ),
                'reportNoFit' => static function () use ($w, $stock, $n): void {
                    [$from, $number] = $stock('RECEIVING');
                    $w->do('warehouse_worker', 'reportNoFit', $from, $number, $n());
                },
                'cancelNoFitReport' => static fn () => $w->do(
                    'trouble_shooter', 'cancelNoFitReport', $any("SELECT id FROM no_fit_reports WHERE status = 'OPEN' ORDER BY id"),
                ),
                'changeStatus' => static fn () => $w->do('admin', 'changeStatus', $pick(array_merge(...$items)), $pick([
                    ItemStatus::Active, ItemStatus::Active, ItemStatus::PhasingOut, ItemStatus::Discontinued,
                ])),
            ];
            // A gyakori lépések súlya nagyobb, különben az avizók átvétel nélkül zárulnának le.
            $names = [
                ...array_keys($steps), ...array_fill(0, 14, 'receive'), ...array_fill(0, 12, 'putAway'),
                ...array_fill(0, 4, 'correctReceipt'), ...array_fill(0, 3, 'arrivePackage'), 'advise', 'cancelNoFitReport',
                'cancelNoFitReport', 'assignStandardLocation',
            ];
            $succeeded = array_fill_keys(array_keys($steps), 0);
            $history = [];
            for ($step = 0; $step < 1500; $step++) {
                $name = $pick($names);
                try {
                    if ($steps[$name]() === false) {
                        continue;
                    }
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
            Assert::true(min($succeeded) > 0, 'Volt sosem sikeres művelet: ' . json_encode($succeeded));
            foreach (['REVERSED', 'COUNT_REQUESTED'] as $status) {
                Assert::true($w->count('inbound_receipts', "status = '{$status}'") > 0, "Nem volt {$status} átvétel.");
            }
        });
    }
};
