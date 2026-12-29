<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\QueryRepository;
use App\Domain\Shared\Page;

/**
 * Listák a felülethez. Minden lekérdezés a látható tulajdonosokra szűr: a NULL mindegyiket, az üres lista egyet sem
 * jelent. A leltárra váró téves mennyiség nem számít átvettnek. Az időpontok ISO UTC alakúak.
 */
final class InboundQueryRepository extends QueryRepository
{
    private const string SELECT_SHIPMENT = 'SELECT s.id, s.shipment_number, s.source, s.carrier_name, s.vehicle_plate,
        s.departed_on, s.created_at FROM inbound_shipments s';
    private const string ACTUAL = '(l.received_quantity - l.count_pending_quantity)';
    /** Kész a tétel, ha a várt mennyisége megvan; nem avizáltnál, ha bármennyit átvettek belőle. */
    private const string LINE_DONE = self::ACTUAL . ' >= GREATEST(l.expected_quantity, 1)';
    /** Kipakolásra váró kolli; a megszüntetett kézi avizóé már nem az. */
    private const string WAITING = "p.status = 'ARRIVED' AND n.status = 'RECEIVING'";
    /** Az okmány szerint a kolliban maradt darab, tételenként. */
    private const string PENDING_LINES = 'FROM inbound_packages p
             JOIN inbound_notices n ON n.id = p.notice_id
             JOIN inbound_lines l ON l.package_id = p.id AND ' . self::ACTUAL . ' < l.expected_quantity
             WHERE ' . self::WAITING;

    /**
     * A folyamatban lévő elöl, azon belül a legújabb. Az állapot a szűrésben és a sorrendben is csak a látható avizóké.
     *
     * @param list<int>|null $ownerIds
     * @param list<NoticeStatus> $statuses üres: mindegyik
     * @return list<array<string, mixed>>
     */
    public function shipments(?array $ownerIds, array $statuses, ?string $search, Page $page): array
    {
        [$where, $parameters] = self::shipmentFilter($ownerIds, $statuses, $search);
        [$owners, $orderParameters] = self::ownerFilter('r.owner_id', $ownerIds, 'order_owner');

        return $this->all(
            self::SELECT_SHIPMENT . " WHERE {$where}
             ORDER BY EXISTS (
                 SELECT 1 FROM inbound_notices r WHERE r.shipment_id = s.id AND r.status = 'RECEIVING'{$owners}
             ) DESC, s.id DESC " . self::limit($page),
            $parameters + $orderParameters,
        );
    }

    /** @param list<int>|null $ownerIds @param list<NoticeStatus> $statuses */
    public function countShipments(?array $ownerIds, array $statuses, ?string $search): int
    {
        [$where, $parameters] = self::shipmentFilter($ownerIds, $statuses, $search);

        return (int) $this->row(
            "SELECT COUNT(*) AS shipment_count FROM inbound_shipments s WHERE {$where}",
            $parameters,
        )['shipment_count'];
    }

    /** @param list<int>|null $ownerIds @return array<string, mixed>|null */
    public function shipment(?array $ownerIds, int $shipmentId): ?array
    {
        [$where, $parameters] = self::shipmentFilter($ownerIds, [], null);

        return $this->all(
            self::SELECT_SHIPMENT . " WHERE s.id = :id AND {$where}",
            ['id' => $shipmentId] + $parameters,
        )[0] ?? null;
    }

    /** @param list<int>|null $ownerIds @param list<int> $shipmentIds @return list<array<string, mixed>> */
    public function noticesOf(?array $ownerIds, array $shipmentIds): array
    {
        return $this->notices($ownerIds, 'n.shipment_id', $shipmentIds);
    }

    /** @param list<int>|null $ownerIds @return array<string, mixed>|null */
    public function notice(?array $ownerIds, int $noticeId): ?array
    {
        return $this->notices($ownerIds, 'n.id', [$noticeId])[0] ?? null;
    }

    /** @param list<int>|null $ownerIds @return array<string, mixed>|null */
    public function package(?array $ownerIds, int $packageId): ?array
    {
        return $this->packages($ownerIds, 'p.id', $packageId)[0] ?? null;
    }

    /** @param list<int>|null $ownerIds @return list<array<string, mixed>> */
    public function packagesOfNotice(?array $ownerIds, int $noticeId): array
    {
        return $this->packages($ownerIds, 'p.notice_id', $noticeId);
    }

    /** @param list<int>|null $ownerIds @return list<array<string, mixed>> */
    public function packagesOfShipment(?array $ownerIds, int $shipmentId): array
    {
        return $this->packages($ownerIds, 'n.shipment_id', $shipmentId);
    }

    /** @param list<int>|null $ownerIds @return list<array<string, mixed>> */
    public function waitingPackages(?array $ownerIds, ?string $number, Page $page): array
    {
        [$where, $parameters] = self::waitingFilter($ownerIds, $number);

        return $this->packageRows("{$where} ORDER BY p.arrived_at, p.id " . self::limit($page), $parameters);
    }

    /** @param list<int>|null $ownerIds */
    public function countWaitingPackages(?array $ownerIds, ?string $number): int
    {
        [$where, $parameters] = self::waitingFilter($ownerIds, $number);

        return (int) $this->row(
            "SELECT COUNT(*) AS total FROM inbound_packages p JOIN inbound_notices n ON n.id = p.notice_id WHERE {$where}",
            $parameters,
        )['total'];
    }

    /** @param list<int>|null $ownerIds @return list<array<string, mixed>> tulajdonosonként és cikkenként egy sor */
    public function pendingItems(?array $ownerIds, Page $page): array
    {
        [$filter, $parameters] = self::ownerFilter('p.owner_id', $ownerIds);

        return array_map(
            // A SUM() eredménye szövegként érkezik.
            static fn (array $row): array => ['pending_quantity' => (int) $row['pending_quantity']] + $row,
            $this->all(
                'SELECT w.id AS owner_id, w.code AS owner_code, w.name AS owner_name, i.id AS item_id, i.item_number,
                        i.name AS item_name, i.status AS item_status, q.pending_quantity, q.package_count
                 FROM (
                     SELECT l.owner_id, l.item_id, SUM(l.expected_quantity - ' . self::ACTUAL . ') AS pending_quantity,
                            COUNT(DISTINCT p.id) AS package_count ' . self::PENDING_LINES . "{$filter}
                     GROUP BY l.owner_id, l.item_id
                 ) q
                 JOIN owners w ON w.id = q.owner_id
                 JOIN items i ON i.id = q.item_id
                 ORDER BY w.name, w.id, i.item_number, i.id " . self::limit($page),
                $parameters,
            ),
        );
    }

    /** @param list<int>|null $ownerIds */
    public function countPendingItems(?array $ownerIds): int
    {
        [$filter, $parameters] = self::ownerFilter('p.owner_id', $ownerIds);

        return (int) $this->row(
            'SELECT COUNT(DISTINCT l.item_id) AS total ' . self::PENDING_LINES . $filter,
            $parameters,
        )['total'];
    }

    /** A meg nem érkezett kollik. @param list<int>|null $ownerIds @return list<array<string, mixed>> */
    public function missingPackages(?array $ownerIds, int $shipmentId): array
    {
        return $this->packages($ownerIds, 'n.shipment_id', $shipmentId, " AND p.status = 'EXPECTED'");
    }

    /**
     * A folyamatban lévő avizók kipakolásra váró kollijai; amíg van ilyen, az átvétel nem fejezhető be.
     *
     * @param list<int>|null $ownerIds
     * @return list<array<string, mixed>>
     */
    public function packagesNotDone(?array $ownerIds, int $shipmentId): array
    {
        return $this->packages($ownerIds, 'n.shipment_id', $shipmentId, " AND p.status = 'ARRIVED' AND n.status = 'RECEIVING'");
    }

    /** Kész kollik, amelyekből semmit nem tároltak be. @param list<int>|null $ownerIds @return list<array<string, mixed>> */
    public function packagesWithoutStock(?array $ownerIds, int $shipmentId): array
    {
        return $this->packages(
            $ownerIds,
            'n.shipment_id',
            $shipmentId,
            " AND p.status = 'DONE' AND " . ReceiptRepository::PACKAGE_WITHOUT_STOCK,
        );
    }

    /**
     * @param list<int>|null $ownerIds
     * @param int|null $itemId csak ennek a cikknek a tételei
     * @return list<array<string, mixed>> a fájl sorrendjében
     */
    public function lines(?array $ownerIds, int $packageId, ?int $itemId = null): array
    {
        return $itemId === null
            ? $this->lineRows($ownerIds, 'p.id = :id', $packageId)
            : $this->lineRows($ownerIds, 'p.id = :id AND l.item_id = :item_id', $packageId, ['item_id' => $itemId]);
    }

    /**
     * A várttól eltérő tételek a megérkezett kollikban, a könyvelés nélküli nem avizált tétel is; a meg nem érkezett kolli minden tétele hiány, ezért az csak a
     * missingPackages() listájában szerepel.
     *
     * @param list<int>|null $ownerIds
     * @return list<array<string, mixed>>
     */
    public function differingLines(?array $ownerIds, int $shipmentId): array
    {
        return $this->lineRows(
            $ownerIds,
            "n.shipment_id = :id AND p.status <> 'EXPECTED' AND " . ReceiptRepository::LINE_DIFFERS,
            $shipmentId,
        );
    }

    /** @param list<int>|null $ownerIds @return list<array<string, mixed>> */
    public function receipts(?array $ownerIds, int $packageId): array
    {
        [$filter, $parameters] = self::ownerFilter('r.owner_id', $ownerIds);

        return $this->all(
            "SELECT r.id, r.item_id, i.item_number, r.quantity, r.status, r.reported_quantity,
                    r.replacement_receipt_id, r.correction_reason, r.corrected_at,
                    m.stock_status, a.barcode AS location, u.display_name AS received_by, o.created_at AS received_at
             FROM inbound_receipts r
             JOIN items i ON i.id = r.item_id
             JOIN stock_operations o ON o.id = r.stock_operation_id
             JOIN stock_movements m ON m.operation_id = o.id
             JOIN locations a ON a.id = m.location_id
             JOIN users u ON u.id = o.user_id
             WHERE r.package_id = :id{$filter} ORDER BY r.id",
            ['id' => $packageId] + $parameters,
        );
    }

    /** @param list<int>|null $ownerIds @return list<array<string, mixed>> */
    public function unknownGoods(?array $ownerIds, int $shipmentId, bool $onlyOpen): array
    {
        [$filter, $parameters] = self::ownerFilter('g.owner_id', $ownerIds);

        return $this->all(
            "SELECT g.id, g.notice_id, g.owner_id, g.package_id, g.description, g.quantity, g.status, g.reported_at,
                    g.resolution_note
             FROM inbound_unknown_goods g JOIN inbound_notices n ON n.id = g.notice_id
             WHERE n.shipment_id = :id{$filter}" . ($onlyOpen ? " AND g.status = 'OPEN'" : '') . ' ORDER BY g.id',
            ['id' => $shipmentId] + $parameters,
        );
    }

    // ---------------------------------------------------------------- Fájlok

    /**
     * Korlátozott felhasználó csak azt a fájlt látja, amelyben a saját avizója vagy hibasora szerepel.
     *
     * @param list<int>|null $ownerIds
     * @return list<array<string, mixed>>
     */
    public function files(?array $ownerIds, ?InboundFileStatus $status, Page $page): array
    {
        [$filter, $parameters] = self::fileFilter($ownerIds, $status);

        return $this->fileRows($filter, $parameters, self::limit($page));
    }

    /** @param list<int>|null $ownerIds */
    public function countFiles(?array $ownerIds, ?InboundFileStatus $status): int
    {
        [$filter, $parameters] = self::fileFilter($ownerIds, $status);

        return (int) $this->row("SELECT COUNT(*) AS total FROM inbound_files f WHERE 1 = 1{$filter}", $parameters)['total'];
    }

    /** @param list<int>|null $ownerIds @return array<string, mixed>|null */
    public function file(?array $ownerIds, int $fileId): ?array
    {
        [$filter, $parameters] = self::fileFilter($ownerIds);

        return $this->fileRows("{$filter} AND f.id = :id", $parameters + ['id' => $fileId], '')[0] ?? null;
    }

    /** @param list<int>|null $ownerIds @param list<int> $fileIds @return list<array<string, mixed>> */
    public function ownersOfFiles(?array $ownerIds, array $fileIds): array
    {
        [$filter, $parameters] = self::ownerFilter('w.id', $ownerIds);
        [$files, $fileParameters] = self::inList('file', $fileIds);

        return $this->all(
            "SELECT x.file_id, w.id, w.code, w.name FROM (
                 SELECT inbound_file_id AS file_id, owner_id FROM inbound_file_errors WHERE owner_id IS NOT NULL
                 UNION
                 SELECT s.inbound_file_id, n.owner_id FROM inbound_shipments s
                 JOIN inbound_notices n ON n.shipment_id = s.id WHERE s.inbound_file_id IS NOT NULL
             ) x JOIN owners w ON w.id = x.owner_id
             WHERE x.file_id IN ({$files}){$filter} ORDER BY x.file_id, w.id",
            $fileParameters + $parameters,
        );
    }

    /**
     * Tulajdonoshoz nem köthető hibasort csak a mindent látó kap.
     *
     * @param list<int>|null $ownerIds
     * @return list<array<string, mixed>> a legutóbbi próbálkozás elöl
     */
    public function fileErrors(?array $ownerIds, int $fileId, Page $page): array
    {
        [$filter, $parameters] = self::ownerFilter('e.owner_id', $ownerIds);

        return $this->all(
            "SELECT e.id, e.attempt, e.owner_id, e.line_number, e.field, e.received_value, e.code, e.message, e.created_at
             FROM inbound_file_errors e WHERE e.inbound_file_id = :id{$filter}
             ORDER BY e.attempt DESC, e.id " . self::limit($page),
            ['id' => $fileId] + $parameters,
        );
    }

    /** @param list<int>|null $ownerIds */
    public function countFileErrors(?array $ownerIds, int $fileId): int
    {
        [$filter, $parameters] = self::ownerFilter('e.owner_id', $ownerIds);

        return (int) $this->row(
            "SELECT COUNT(*) AS total FROM inbound_file_errors e WHERE e.inbound_file_id = :id{$filter}",
            ['id' => $fileId] + $parameters,
        )['total'];
    }

    // ---------------------------------------------------------------- Részlépések

    /**
     * @param list<int>|null $ownerIds
     * @param list<NoticeStatus> $statuses
     * @return array{string, array<string, int|string>} feltétel az s táblára, és a paraméterei
     */
    private static function shipmentFilter(?array $ownerIds, array $statuses, ?string $search): array
    {
        [$notice, $parameters] = self::ownerFilter('n.owner_id', $ownerIds);
        if ($statuses !== []) {
            [$list, $statusParameters] = self::inList('status', array_column($statuses, 'value'));
            $notice .= " AND n.status IN ({$list})";
            $parameters += $statusParameters;
        }
        $where = "EXISTS (SELECT 1 FROM inbound_notices n WHERE n.shipment_id = s.id{$notice})";
        if ($search !== null) {
            // A szállítmányazonosító tárolt alakja pontos egyezésű; a keresésnél a kis- és nagybetű itt sem számít.
            $where .= ' AND (s.shipment_number COLLATE utf8mb4_hu_0900_ai_ci LIKE :number OR s.vehicle_plate LIKE :plate)';
            $pattern = '%' . addcslashes($search, '\\%_') . '%';
            $parameters += ['number' => $pattern, 'plate' => $pattern];
        }

        return [$where, $parameters];
    }

    /** @param list<int>|null $ownerIds @param list<int> $ids @return list<array<string, mixed>> */
    private function notices(?array $ownerIds, string $column, array $ids): array
    {
        [$filter, $parameters] = self::ownerFilter('n.owner_id', $ownerIds);
        [$list, $idParameters] = self::inList('id', $ids);

        return $this->all(
            "SELECT n.id, n.shipment_id, n.shipment_number, n.owner_id, w.code AS owner_code, w.name AS owner_name,
                    n.status, n.original_notice_id, n.created_at, n.closed_at, n.closing_note,
                    (SELECT COUNT(*) FROM inbound_packages p WHERE p.notice_id = n.id) AS package_count,
                    (SELECT COUNT(*) FROM inbound_packages p WHERE p.notice_id = n.id AND p.status <> 'EXPECTED')
                        AS arrived_count,
                    (SELECT COUNT(*) FROM inbound_packages p WHERE p.notice_id = n.id AND p.status = 'DONE')
                        AS done_count
             FROM inbound_notices n JOIN owners w ON w.id = n.owner_id
             WHERE {$column} IN ({$list}){$filter} ORDER BY n.shipment_id, n.id",
            $idParameters + $parameters,
        );
    }

    /** @param list<int>|null $ownerIds @return list<array<string, mixed>> */
    private function packages(?array $ownerIds, string $column, int $id, string $condition = ''): array
    {
        [$filter, $parameters] = self::ownerFilter('p.owner_id', $ownerIds);

        return $this->packageRows("{$column} = :id{$condition}{$filter} ORDER BY p.id", ['id' => $id] + $parameters);
    }

    /** @param array<string, int|string> $parameters @return list<array<string, mixed>> */
    private function packageRows(string $condition, array $parameters): array
    {
        $packages = $this->all(
            "SELECT p.id, p.notice_id, n.shipment_id, n.shipment_number, n.status AS notice_status, s.source, p.owner_id,
                    w.name AS owner_name, p.package_number, p.package_type, p.sequence_number, v.invoice_number,
                    p.origin, p.status, z.barcode AS zone, p.arrived_at, p.done_at, d.display_name AS done_by, "
                    . ReceiptRepository::PACKAGE_HAS_STOCK . " AS has_receipts,
                    EXISTS (
                        SELECT 1 FROM no_fit_reports r WHERE r.package_id = p.id AND (r.status = 'OPEN' OR EXISTS (
                            SELECT 1 FROM transfer_tasks t
                            WHERE t.no_fit_report_id = r.id AND t.status IN ('PENDING', 'IN_PROGRESS')
                        ))
                    ) AS has_open_no_fit,
                    (SELECT COUNT(*) FROM inbound_lines l WHERE l.package_id = p.id) AS line_count,
                    (SELECT COUNT(*) FROM inbound_lines l WHERE l.package_id = p.id AND " . self::LINE_DONE . ")
                        AS received_line_count
             FROM inbound_packages p
             JOIN inbound_notices n ON n.id = p.notice_id
             JOIN inbound_shipments s ON s.id = n.shipment_id
             JOIN owners w ON w.id = p.owner_id
             LEFT JOIN locations z ON z.id = p.zone_location_id
             LEFT JOIN users d ON d.id = p.done_by
             LEFT JOIN inbound_invoices v ON v.id = p.invoice_id
             WHERE {$condition}",
            $parameters,
        );

        return array_map(static fn (array $package): array => [
            'has_receipts' => $package['has_receipts'] === 1,
            'has_open_no_fit' => $package['has_open_no_fit'] === 1,
        ] + $package, $packages);
    }

    /** @param list<int>|null $ownerIds @return array{string, array<string, int|string>} feltétel a p és az n táblára */
    private static function waitingFilter(?array $ownerIds, ?string $number): array
    {
        [$filter, $parameters] = self::ownerFilter('p.owner_id', $ownerIds);
        if ($number !== null) {
            $filter .= ' AND p.package_number = :number';
            $parameters['number'] = $number;
        }

        return [self::WAITING . $filter, $parameters];
    }

    /**
     * @param list<int>|null $ownerIds
     * @param array<string, int> $extra a feltétel további paraméterei
     * @return list<array<string, mixed>>
     */
    private function lineRows(?array $ownerIds, string $condition, int $id, array $extra = []): array
    {
        [$filter, $parameters] = self::ownerFilter('l.owner_id', $ownerIds);

        return $this->all(
            'SELECT l.id, p.notice_id, l.package_id, p.package_number, l.owner_id, l.item_id, i.item_number,
                    i.name AS item_name, i.status AS item_status, l.origin, l.purchase_order_number,
                    l.purchase_order_line, l.expected_quantity, ' . self::ACTUAL . " AS received_quantity,
                    l.damaged_quantity, l.on_hold_quantity, l.count_pending_quantity, l.value_amount, l.value_currency
             FROM inbound_lines l
             JOIN inbound_packages p ON p.id = l.package_id
             JOIN inbound_notices n ON n.id = p.notice_id
             JOIN items i ON i.id = l.item_id
             WHERE {$condition}{$filter} ORDER BY p.id, l.id",
            ['id' => $id] + $extra + $parameters,
        );
    }

    /** @param array<string, int|string> $parameters @return list<array<string, mixed>> */
    private function fileRows(string $filter, array $parameters, string $limit): array
    {
        return $this->all(
            "SELECT f.id, c.code AS channel_code, f.original_name, f.status, f.attempt_count, f.received_at,
                    f.finished_at, f.rejection_reason
             FROM inbound_files f JOIN interface_channels c ON c.id = f.channel_id
             WHERE 1 = 1{$filter} ORDER BY f.id DESC {$limit}",
            $parameters,
        );
    }

    /** @param list<int>|null $ownerIds @return array{string, array<string, int|string>} „ AND …” feltétel az f táblára */
    private static function fileFilter(?array $ownerIds, ?InboundFileStatus $status = null): array
    {
        [$filter, $parameters] = $status === null
            ? ['', []]
            : [' AND f.status = :status', ['status' => $status->value]];
        if ($ownerIds === null) {
            return [$filter, $parameters];
        }
        [$errors, $errorParameters] = self::ownerFilter('e.owner_id', $ownerIds, 'error_owner');
        [$notices, $noticeParameters] = self::ownerFilter('n.owner_id', $ownerIds, 'notice_owner');

        return [
            "{$filter} AND (EXISTS (SELECT 1 FROM inbound_file_errors e WHERE e.inbound_file_id = f.id{$errors})
                 OR EXISTS (SELECT 1 FROM inbound_shipments s JOIN inbound_notices n ON n.shipment_id = s.id
                            WHERE s.inbound_file_id = f.id{$notices}))",
            $parameters + $errorParameters + $noticeParameters,
        ];
    }

    private static function limit(Page $page): string
    {
        return "LIMIT {$page->size} OFFSET {$page->offset()}";
    }
}
