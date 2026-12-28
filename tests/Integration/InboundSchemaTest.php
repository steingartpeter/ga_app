<?php

declare(strict_types=1);

use App\Domain\User\Permission;
use Tests\Support\Assert;
use Tests\Support\Suite;
use Tests\Support\World;

/*
 * A beérkeztetés táblái: egy szabályos szállítmány felvehető, a szabálysértő sort az adatbázis utasítja el.
 * Minden adat kitalált.
 */
return static function (Suite $suite): void {
    $insert = static function (World $w, string $table, array $row): int {
        $columns = implode(', ', array_keys($row));
        $w->sql("INSERT INTO {$table} ({$columns}) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));

        return (int) $w->environment->admin->lastInsertId();
    };

    /** T1 és T2 közös kamionja; T1 kollijában a cikk két beszerzési tétellel, 4 és 3 darabbal szerepel. */
    $build = static function (World $w) use ($insert): array {
        $d = ['user' => $w->userId(), 't1' => $w->owner('T1'), 't2' => $w->owner('T2')];
        $d['item'] = $w->item($d['t1'], 'DEMO100');
        $d['item2'] = $w->item($d['t1'], 'DEMO200');
        $d['foreign'] = $w->item($d['t2'], 'DEMO100');
        $d['channel'] = $insert($w, 'interface_channels', [
            'code' => 'minta', 'name' => 'Minta', 'direction' => 'INBOUND', 'format' => 'COLLI_LIST',
            'transport' => 'LOCAL', 'directory' => 'minta', 'file_pattern' => '*.csv',
            'completeness' => 'RENAME', 'after_download' => 'DELETE',
        ]);
        $insert($w, 'interface_channel_owners', ['channel_id' => $d['channel'], 'owner_id' => $d['t1'], 'external_code' => '10001']);
        $d['file'] = $insert($w, 'inbound_files', [
            'channel_id' => $d['channel'], 'original_name' => 'minta.csv', 'stored_name' => 'f1.csv',
            'size_bytes' => 10, 'sha256' => str_repeat('a', 64),
        ]);
        $d['shipment'] = $insert($w, 'inbound_shipments', [
            'source' => 'FILE', 'inbound_file_id' => $d['file'], 'shipment_number' => '500001',
            'carrier_name' => 'MINTA FUVAR', 'vehicle_plate' => 'ABC123', 'departed_on' => '2030-01-15',
        ]);
        foreach (['t1', 't2'] as $owner) {
            $d["notice_{$owner}"] = $insert($w, 'inbound_notices', [
                'shipment_id' => $d['shipment'], 'shipment_number' => '500001', 'owner_id' => $d[$owner],
            ]);
        }
        $d['invoice'] = $insert($w, 'inbound_invoices', [
            'notice_id' => $d['notice_t1'], 'owner_id' => $d['t1'], 'invoice_number' => '9001',
        ]);
        $package = static fn (string $number): int => $insert($w, 'inbound_packages', [
            'notice_id' => $d['notice_t1'], 'owner_id' => $d['t1'], 'invoice_id' => $d['invoice'],
            'package_number' => $number, 'package_type' => 'DOBOZ', 'sequence_number' => 1, 'origin' => 'ADVISED',
        ]);
        $d['package'] = $package('70001');
        $d['package2'] = $package('70002');
        foreach ([[1, '000010', 4], [2, '000020', 3]] as [$n, $poLine, $quantity]) {
            $d["line{$n}"] = $insert($w, 'inbound_lines', [
                'package_id' => $d['package'], 'owner_id' => $d['t1'], 'item_id' => $d['item'], 'origin' => 'ADVISED',
                'purchase_order_number' => '4500000001', 'purchase_order_line' => $poLine,
                'expected_quantity' => $quantity, 'value_amount' => '620.50', 'value_currency' => 'EUR',
            ]);
        }
        $w->sql(
            "UPDATE inbound_packages SET status = 'ARRIVED', arrived_by = ?, arrived_at = UTC_TIMESTAMP(3), zone_location_id = ?
             WHERE id = ?",
            [$d['user'], $w->locations[$w->zone()], $d['package']],
        );
        $w->sql("UPDATE inbound_notices SET status = 'RECEIVING'");
        $w->location('N1', 'NEW_PART');
        $received = $w->do('warehouse_worker', 'receive', $d['package'], 'DEMO100', 'N1', 6);
        $d['operation'] = $received->operationId;
        $d['receipt'] = $received->receiptId;

        return $d;
    };

    $suite->integration('Beérkezési séma: a szabályos szállítmány felvehető, az elosztás összege egyezik', static function (World $w) use ($build): void {
        $d = $build($w);
        Assert::same(['6'], array_map('strval', $w->column(
            'SELECT SUM(quantity) FROM inbound_receipt_lines WHERE receipt_id = ?',
            [$d['receipt']],
        )));
        Assert::same(['620.50', '620.50'], $w->column('SELECT value_amount FROM inbound_lines ORDER BY id'));
    });

    // Név → [várt MySQL-hibakód, tábla, a szabályos sorhoz képest hibás sor]. 1062: ismétlődés, 1452: idegen kulcs, 3819: CHECK.
    $line = static fn (array $d, array $change = []): array => $change + [
        'package_id' => $d['package2'], 'owner_id' => $d['t1'], 'item_id' => $d['item2'], 'origin' => 'ADVISED',
        'purchase_order_number' => '4500000009', 'purchase_order_line' => '000010', 'expected_quantity' => 1,
    ];
    $file = static fn (array $d, array $change = []): array => $change + [
        'channel_id' => $d['channel'], 'original_name' => 'b.csv', 'stored_name' => 'f2.csv', 'size_bytes' => 1,
        'sha256' => str_repeat('b', 64),
    ];
    $channel = static fn (array $change): array => $change + [
        'code' => 'masik', 'name' => 'Másik', 'direction' => 'INBOUND', 'format' => 'COLLI_LIST', 'transport' => 'SFTP',
        'host' => 'sftp.example.test', 'username' => 'minta', 'secret_key' => 'minta', 'host_key_fingerprint' => 'SHA256:minta',
        'directory' => '/be', 'file_pattern' => '*.csv', 'completeness' => 'RENAME', 'after_download' => 'DELETE',
    ];
    $cases = [
        'azonos tartalmú fájl' => [1062, 'inbound_files', static fn (array $d): array => $file($d, ['sha256' => str_repeat('a', 64)])],
        'útvonalat tartalmazó tárolt fájlnév' => [3819, 'inbound_files', static fn (array $d): array => $file($d, ['stored_name' => '../f2.csv'])],
        'elvetett fájl indok nélkül' => [3819, 'inbound_files', static fn (array $d): array => $file($d, [
            'status' => 'REJECTED', 'attempt_count' => 1, 'finished_at' => '2030-01-15', 'rejected_by' => $d['user'],
        ])],
        'SFTP-csatorna kiszolgálókulcs nélkül' => [3819, 'interface_channels', static fn (): array => $channel(['host_key_fingerprint' => null])],
        'titkosítatlan FTP' => [3819, 'interface_channels', static fn (): array => $channel(['transport' => 'FTP'])],
        'bejövő csatorna teljességi módszer nélkül' => [3819, 'interface_channels', static fn (): array => $channel(['completeness' => null])],
        'azonos beszállító-azonosító két tulajdonosnál' => [1062, 'interface_channel_owners', static fn (array $d): array => [
            'channel_id' => $d['channel'], 'owner_id' => $d['t2'], 'external_code' => '10001',
        ]],
        'fájlból származó szállítmány fájl nélkül' => [3819, 'inbound_shipments', static fn (): array => [
            'source' => 'FILE', 'shipment_number' => '500002', 'carrier_name' => 'X', 'vehicle_plate' => 'X', 'departed_on' => '2030-01-15',
        ]],
        'avizó a szállítmányétól eltérő azonosítóval' => [1452, 'inbound_notices', static fn (array $d): array => [
            'shipment_id' => $d['manual'], 'shipment_number' => '500009', 'owner_id' => $d['t1'],
        ]],
        'azonos szállítmányazonosító egy tulajdonosnál' => [1062, 'inbound_notices', static fn (array $d): array => [
            'shipment_id' => $d['manual'], 'shipment_number' => '500001', 'owner_id' => $d['t1'],
        ]],
        'azonos számla egy tulajdonosnál' => [1062, 'inbound_invoices', static fn (array $d): array => [
            'notice_id' => $d['notice_t1'], 'owner_id' => $d['t1'], 'invoice_number' => '9001',
        ]],
        'számla más tulajdonos avizóján' => [1452, 'inbound_invoices', static fn (array $d): array => [
            'notice_id' => $d['notice_t1'], 'owner_id' => $d['t2'], 'invoice_number' => '9002',
        ]],
        'kolli más tulajdonos számlájával' => [1452, 'inbound_packages', static fn (array $d): array => [
            'notice_id' => $d['notice_t2'], 'owner_id' => $d['t2'], 'invoice_id' => $d['invoice'],
            'package_number' => '70009', 'sequence_number' => 1, 'origin' => 'ADVISED',
        ]],
        'átvett kolli átvevő nélkül' => [3819, 'inbound_packages', static fn (array $d): array => [
            'notice_id' => $d['notice_t2'], 'owner_id' => $d['t2'], 'package_number' => '70009', 'origin' => 'UNADVISED', 'status' => 'ARRIVED',
        ]],
        'várt kolli átvételi zónával' => [3819, 'inbound_packages', static fn (array $d): array => [
            'notice_id' => $d['notice_t2'], 'owner_id' => $d['t2'], 'package_number' => '70009', 'origin' => 'UNADVISED',
            'zone_location_id' => $d['zone'],
        ]],
        'kipakolásra váró kolli nem átvételi zónában' => [1452, 'inbound_packages', static fn (array $d): array => [
            'notice_id' => $d['notice_t2'], 'owner_id' => $d['t2'], 'package_number' => '70009', 'origin' => 'UNADVISED',
            'status' => 'ARRIVED', 'arrived_by' => $d['user'], 'arrived_at' => '2030-01-15', 'zone_location_id' => $d['location'],
        ]],
        'kész kolli készre jelentő nélkül' => [3819, 'inbound_packages', static fn (array $d): array => [
            'notice_id' => $d['notice_t2'], 'owner_id' => $d['t2'], 'package_number' => '70009', 'origin' => 'UNADVISED',
            'status' => 'DONE', 'arrived_by' => $d['user'], 'arrived_at' => '2030-01-15', 'zone_location_id' => $d['zone'],
        ]],
        'nyitott jelzés kolli nélkül' => [3819, 'no_fit_reports', static fn (array $d): array => [
            'owner_id' => $d['t1'], 'item_id' => $d['item'], 'receiving_location_id' => $d['zone'],
            'standard_location_id' => $d['location'], 'quantity' => 1, 'reported_by' => $d['user'],
        ]],
        'jelzés más tulajdonos kollijához' => [1452, 'no_fit_reports', static fn (array $d): array => [
            'owner_id' => $d['t2'], 'item_id' => $d['foreign'], 'package_id' => $d['package'],
            'standard_location_id' => $d['location'], 'quantity' => 1, 'reported_by' => $d['user'],
        ]],
        'készlet átvételi zónában' => [3819, 'stock', static fn (array $d): array => [
            'owner_id' => $d['t1'], 'item_id' => $d['item'], 'location_id' => $d['zone'], 'location_type' => 'RECEIVING',
            'stock_status' => 'AVAILABLE', 'quantity' => 1,
        ]],
        'idegen cikk a kolliban' => [1452, 'inbound_lines', static fn (array $d): array => $line($d, ['item_id' => $d['foreign']])],
        'azonos beszerzési tétel egy kolliban' => [1062, 'inbound_lines', static fn (array $d): array => $line($d, [
            'package_id' => $d['package'], 'purchase_order_number' => '4500000001',
        ])],
        'avizált tétel nulla darabbal' => [3819, 'inbound_lines', static fn (array $d): array => $line($d, ['expected_quantity' => 0])],
        'avizált tétel beszerzési tétel nélkül' => [3819, 'inbound_lines', static fn (array $d): array => $line($d, ['purchase_order_line' => null])],
        'érték pénznem nélkül' => [3819, 'inbound_lines', static fn (array $d): array => $line($d, ['value_amount' => '1.00'])],
        'több sérült, mint átvett' => [3819, 'inbound_lines', static fn (array $d): array => $line($d, ['received_quantity' => 1, 'damaged_quantity' => 2])],
        'átvétel a készletművelettől eltérő mennyiséggel' => [1452, 'inbound_receipts', static fn (array $d): array => [
            'package_id' => $d['package'], 'owner_id' => $d['t1'], 'item_id' => $d['item'], 'stock_operation_id' => $d['operation2'], 'quantity' => 4,
        ]],
        'egy készletművelet két átvételhez' => [1062, 'inbound_receipts', static fn (array $d): array => [
            'package_id' => $d['package2'], 'owner_id' => $d['t1'], 'item_id' => $d['item'], 'stock_operation_id' => $d['operation'], 'quantity' => 6,
        ]],
        'visszakönyvelés visszakönyvelő művelet nélkül' => [3819, 'inbound_receipts', static fn (array $d): array => [
            'package_id' => $d['package'], 'owner_id' => $d['t1'], 'item_id' => $d['item'], 'stock_operation_id' => $d['operation2'], 'quantity' => 5,
            'status' => 'REVERSED', 'corrected_by' => $d['user'], 'corrected_at' => '2030-01-15', 'correction_reason' => 'Elírás',
        ]],
        'elosztás másik kolli tételére' => [1452, 'inbound_receipt_lines', static fn (array $d): array => [
            'receipt_id' => $d['receipt'], 'line_id' => $d['other_line'], 'package_id' => $d['package'],
            'owner_id' => $d['t1'], 'item_id' => $d['item'], 'quantity' => 1,
        ]],
        'téves átvétel leltárkérése átvétel nélkül' => [3819, 'count_requests', static fn (array $d): array => [
            'owner_id' => $d['t1'], 'location_id' => $d['location'], 'item_id' => $d['item'], 'reason_code' => 'RECEIPT_ERROR', 'requested_by' => $d['user'],
        ]],
        'kimenő üzenet útvonalat tartalmazó fájlnévvel' => [3819, 'outbox_messages', static fn (array $d): array => [
            'owner_id' => $d['t1'], 'message_type' => 'RECEIPT_FEEDBACK', 'reference_id' => 1, 'file_name' => '../a.csv', 'content' => '',
        ]],
        'kimenő üzenet más tulajdonos csatornáján' => [1452, 'outbox_messages', static fn (array $d): array => [
            'owner_id' => $d['t2'], 'channel_id' => $d['channel'], 'message_type' => 'RECEIPT_FEEDBACK', 'reference_id' => 1,
            'file_name' => 'a.csv', 'content' => '',
        ]],
        'hiányos cikkméret' => [3819, 'items', static fn (array $d): array => [
            'owner_id' => $d['t1'], 'item_number' => 'DEMO300', 'name' => 'Próbacikk', 'length_mm' => 10,
        ]],
        'sérült áru NEW_PART helyen' => [3819, 'stock', static fn (array $d): array => [
            'owner_id' => $d['t1'], 'item_id' => $d['item'], 'location_id' => $d['new_part'], 'location_type' => 'NEW_PART',
            'stock_status' => 'DAMAGED', 'quantity' => 1,
        ]],
    ];
    foreach ($cases as $name => [$code, $table, $row]) {
        $suite->integration("Beérkezési séma, elutasítva: {$name}", static function (World $w) use ($build, $insert, $line, $code, $table, $row): void {
            $d = $build($w);
            $d['operation2'] = $w->receive($d['t1'], $d['item'], 'N1', 5)->operationId;
            $d['other_line'] = $insert($w, 'inbound_lines', $line($d, ['item_id' => $d['item'], 'purchase_order_line' => '000090']));
            $d['location'] = $w->locations['N1'];
            $d['zone'] = $w->locations[$w->zone()];
            $d['new_part'] = $w->location('N2', 'NEW_PART');
            $w->sql('UPDATE locations SET owner_id = ? WHERE id = ?', [$d['t1'], $d['new_part']]);
            $d['manual'] = $insert($w, 'inbound_shipments', [
                'source' => 'MANUAL', 'shipment_number' => '500001', 'created_by' => $d['user'],
            ]);
            // A második művelet átvétele csak erre a próbára hiányzik; a végén minden visszagördül.
            $w->environment->admin->beginTransaction();
            foreach (['inbound_receipt_lines rl JOIN inbound_receipts r ON r.id = rl.receipt_id' => 'rl', 'inbound_receipts r' => 'r'] as $from => $alias) {
                $w->sql("DELETE {$alias} FROM {$from} WHERE r.stock_operation_id = ?", [$d['operation2']]);
            }
            $before = $w->count($table);
            $e = Assert::throws(PDOException::class, static fn (): int => $insert($w, $table, $row($d)));
            Assert::same($code, $e->errorInfo[1], $e->getMessage());
            Assert::same($before, $w->count($table));
            $w->environment->admin->rollBack();
            $w->sql('UPDATE locations SET owner_id = NULL WHERE id = ?', [$d['new_part']]);
        });
    }

    $suite->integration('A jogosultságok azonosak a kódban és az adatbázisban, a foglalás kivételével', static function (World $w): void {
        $codes = array_map(static fn (Permission $p): string => $p->value, Permission::cases());
        $expected = array_values(array_diff($codes, [Permission::StockReserve->value]));
        $stored = $w->column('SELECT code FROM permissions');
        sort($expected);
        sort($stored);
        Assert::same($expected, $stored);
    });
};
