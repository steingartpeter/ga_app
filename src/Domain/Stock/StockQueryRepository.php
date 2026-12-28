<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Core\QueryRepository;
use App\Domain\Location\LocationType;

/**
 * A betárolás, az új cikkek, a jelzések, az áthelyezések és a zárolások megjelenítendő adatai. Nem zárol és nem ír; a
 * tulajdonosi szűrő mindig a hívótól jön, NULL esetén mindegyik tulajdonos látszik.
 */
final class StockQueryRepository extends QueryRepository
{
    private const string ITEM = 'i.id AS item_id, i.item_number, i.name AS item_name, i.status AS item_status, i.owner_id,
            w.name AS owner_name';
    private const string ITEM_DIMENSIONS = 'i.length_mm, i.width_mm, i.height_mm, i.weight_g';
    /** Az l helyet bármilyen szerepben használó nyitott feladat; a hívó további feltételt fűzhet hozzá. */
    private const string OPEN_TASK_AT_LOCATION = "SELECT 1 FROM transfer_tasks t
            WHERE t.status IN ('PENDING', 'IN_PROGRESS')
              AND l.id IN (t.source_location_id, t.target_location_id, t.previous_target_location_id)";
    /** A rögzített alapszűrésnek megfelelő helyek: aktívak, és semmi nem köti őket. */
    private const string FREE_STORAGE = "FROM locations l
            WHERE l.type = 'STORAGE' AND l.status = 'ACTIVE' AND l.owner_id IS NULL
              AND NOT EXISTS (SELECT 1 FROM location_assignments a WHERE a.location_id = l.id)
              AND NOT EXISTS (SELECT 1 FROM stock s WHERE s.location_id = l.id)
              AND NOT EXISTS (" . self::OPEN_TASK_AT_LOCATION . ')';

    /** @param list<int>|null $ownerIds @return array<string, mixed>|null a cikk mezői és méretei */
    public function item(?array $ownerIds, int $itemId): ?array
    {
        [$filter, $parameters] = self::ownerFilter('i.owner_id', $ownerIds);

        return $this->row(
            'SELECT ' . self::ITEM . ', ' . self::ITEM_DIMENSIONS . " FROM items i JOIN owners w ON w.id = i.owner_id
             WHERE i.id = :item_id{$filter}",
            ['item_id' => $itemId] + $parameters,
        );
    }

    /** @param list<int>|null $ownerIds @return list<array<string, mixed>> a helyen álló áru; a nullás sor nem látszik */
    public function stockAt(?array $ownerIds, int $locationId): array
    {
        [$filter, $parameters] = self::ownerFilter('s.owner_id', $ownerIds);

        return $this->all(
            'SELECT ' . self::ITEM . ", s.stock_status, s.quantity, s.reserved_quantity,
                    s.quantity - s.reserved_quantity AS free_quantity
             FROM stock s JOIN items i ON i.id = s.item_id JOIN owners w ON w.id = s.owner_id
             WHERE s.location_id = :location_id AND s.quantity > 0{$filter}
             ORDER BY i.item_number, i.id, s.stock_status",
            ['location_id' => $locationId] + $parameters,
        );
    }

    /** @param list<int>|null $ownerIds @return array<string, mixed>|null a helyhez rendelt cikk és méretei */
    public function assignedItem(?array $ownerIds, int $locationId): ?array
    {
        [$filter, $parameters] = self::ownerFilter('a.owner_id', $ownerIds);

        return $this->row(
            'SELECT ' . self::ITEM . ', ' . self::ITEM_DIMENSIONS . " FROM location_assignments a JOIN items i ON i.id = a.item_id
             JOIN owners w ON w.id = a.owner_id WHERE a.location_id = :location_id{$filter}",
            ['location_id' => $locationId] + $parameters,
        );
    }

    // ---------------------------------------------------------------- Használható helyek

    /** @return list<string> vonalkódok */
    public function freeLocations(?string $search, int $limit): array
    {
        [$filter, $parameters] = self::barcodeFilter($search);

        return array_column($this->all(
            'SELECT l.barcode ' . self::FREE_STORAGE . "{$filter} ORDER BY l.barcode LIMIT {$limit}",
            $parameters,
        ), 'barcode');
    }

    public function countFreeLocations(?string $search): int
    {
        [$filter, $parameters] = self::barcodeFilter($search);

        return (int) $this->row('SELECT COUNT(*) AS total ' . self::FREE_STORAGE . $filter, $parameters)['total'];
    }

    /**
     * A cikkhez valószínűleg használható NEW_PART vagy BLOCKED helyek, elöl az, ahol már áll belőle. Csak a jelölteket szűkíti: a
     * döntés a StockRules::assertUnassignedTarget() szabályáé.
     *
     * @return list<array<string, mixed>> a locations tábla sorai
     */
    public function unassignedCandidates(LocationType $type, int $ownerId, int $itemId, int $limit): array
    {
        return $this->all(
            "SELECT l.id, l.barcode, l.type, l.status, l.owner_id FROM locations l
             WHERE l.type = :type AND l.status = 'ACTIVE' AND (l.owner_id IS NULL OR l.owner_id = :owner_id)
               AND NOT EXISTS (
                   SELECT 1 FROM stock o WHERE o.location_id = l.id AND o.item_id <> :other_item AND o.quantity > 0
               )
               AND NOT EXISTS (" . self::OPEN_TASK_AT_LOCATION . " AND t.item_id <> :task_item)
             ORDER BY EXISTS (
                 SELECT 1 FROM stock m WHERE m.location_id = l.id AND m.item_id = :own_item AND m.quantity > 0
             ) DESC, l.barcode
             LIMIT {$limit}",
            [
                'type' => $type->value,
                'owner_id' => $ownerId,
                'other_item' => $itemId,
                'task_item' => $itemId,
                'own_item' => $itemId,
            ],
        );
    }

    /** @param list<int> $itemIds @return array<int, string> cikk → a standard helyének vonalkódja */
    public function standardLocations(array $itemIds): array
    {
        [$list, $parameters] = self::inList('item', $itemIds);

        return array_column($this->all(
            // Az egyedi kulcs a tulajdonossal kezdődik, ezért a cikkeken át érhető el.
            "SELECT i.id, l.barcode FROM items i
             JOIN location_assignments a ON a.owner_id = i.owner_id AND a.item_id = i.id
             JOIN locations l ON l.id = a.location_id WHERE i.id IN ({$list})",
            $parameters,
        ), 'barcode', 'id');
    }

    // ---------------------------------------------------------------- Új cikkek

    /**
     * Új cikk helyen álló, betárolható állapotú áru, helyenként egy sor.
     *
     * @param list<int>|null $ownerIds
     * @param int|null $itemId NULL: minden cikk, amelynek még nincs standard helye
     * @return list<array<string, mixed>>
     */
    public function newPartStock(?array $ownerIds, ?int $itemId = null): array
    {
        [$filter, $parameters] = self::ownerFilter('s.owner_id', $ownerIds);
        if ($itemId === null) {
            $filter .= ' AND NOT EXISTS (
                SELECT 1 FROM location_assignments a WHERE a.owner_id = s.owner_id AND a.item_id = s.item_id
            )';
        } else {
            $filter .= ' AND s.item_id = :item_id';
            $parameters['item_id'] = $itemId;
        }

        return $this->all(
            'SELECT ' . self::ITEM . ', ' . self::ITEM_DIMENSIONS . ", s.id AS stock_id, s.quantity, s.reserved_quantity,
                    l.id AS location_id, l.barcode, l.type, l.status
             FROM locations l
             JOIN stock s ON s.location_id = l.id
             JOIN items i ON i.id = s.item_id
             JOIN owners w ON w.id = s.owner_id
             WHERE l.type = 'NEW_PART' AND s.stock_status = 'AVAILABLE' AND s.quantity > 0{$filter}
             ORDER BY i.item_number, i.id, l.barcode",
            $parameters,
        );
    }

    // ---------------------------------------------------------------- Jelzések és áthelyezések

    /** A kolli jelzései időrendben, az azokból indult, le nem mondott áthelyezéssel. @return list<array<string, mixed>> */
    public function reportsOfPackage(int $packageId): array
    {
        return $this->all(
            "SELECT r.item_id, r.id, r.status, t.id AS transfer_id, t.status AS transfer_status
             FROM no_fit_reports r
             LEFT JOIN transfer_tasks t ON t.no_fit_report_id = r.id AND t.status <> 'CANCELLED'
             WHERE r.package_id = :package_id ORDER BY r.id",
            ['package_id' => $packageId],
        );
    }

    /**
     * @param list<int>|null $ownerIds
     * @param int|null $reportId NULL: a nyitottak, a legrégebbi elöl; megadva lezárt is lehet
     * @return list<array<string, mixed>>
     */
    public function reports(?array $ownerIds, ?int $reportId = null): array
    {
        [$filter, $parameters] = self::ownerFilter('r.owner_id', $ownerIds);
        if ($reportId !== null) {
            $parameters['report_id'] = $reportId;
        }

        return $this->all(
            'SELECT r.id, r.status, r.quantity, ' . self::ITEM . ', ' . self::ITEM_DIMENSIONS . ",
                    r.package_id, p.package_number, r.standard_location_id, standard.barcode AS standard_location,
                    reporter.display_name AS reported_by, r.reported_at, closer.display_name AS closed_by, r.closed_at,
                    t.id AS transfer_id
             FROM no_fit_reports r
             JOIN items i ON i.id = r.item_id
             JOIN owners w ON w.id = r.owner_id
             LEFT JOIN inbound_packages p ON p.id = r.package_id
             JOIN locations standard ON standard.id = r.standard_location_id
             JOIN users reporter ON reporter.id = r.reported_by
             LEFT JOIN users closer ON closer.id = r.closed_by
             LEFT JOIN transfer_tasks t ON t.no_fit_report_id = r.id AND t.status <> 'CANCELLED'
             WHERE " . ($reportId === null ? "r.status = 'OPEN'" : 'r.id = :report_id') . "{$filter}
             ORDER BY r.reported_at, r.id",
            $parameters,
        );
    }

    /**
     * Teljes áthelyezések; a zárolás és a feloldás feladata itt nem látszik.
     *
     * @param list<int>|null $ownerIds
     * @param int|null $taskId NULL: a nyitottak, a jelzésből indultak elöl; megadva lezárt is lehet
     * @return list<array<string, mixed>>
     */
    public function transfers(?array $ownerIds, ?int $taskId = null): array
    {
        [$filter, $parameters] = self::ownerFilter('t.owner_id', $ownerIds);
        if ($taskId !== null) {
            $parameters['task_id'] = $taskId;
        }

        return $this->all(
            'SELECT t.id, t.status, t.quantity, t.no_fit_report_id, ' . self::ITEM . ",
                    source.barcode AS source, target.barcode AS target, previous.barcode AS previous_target,
                    r.package_id, p.package_number,
                    t.executor_id, executor.display_name AS executor_name, starter.display_name AS started_by,
                    t.started_at AS created_at
             FROM transfer_tasks t
             JOIN items i ON i.id = t.item_id
             JOIN owners w ON w.id = t.owner_id
             JOIN locations source ON source.id = t.source_location_id
             JOIN locations target ON target.id = t.target_location_id
             LEFT JOIN locations previous ON previous.id = t.previous_target_location_id
             LEFT JOIN no_fit_reports r ON r.id = t.no_fit_report_id
             LEFT JOIN inbound_packages p ON p.id = r.package_id
             LEFT JOIN users executor ON executor.id = t.executor_id
             JOIN users starter ON starter.id = t.started_by
             WHERE t.task_type = 'FULL' AND "
                . ($taskId === null ? "t.status IN ('PENDING', 'IN_PROGRESS')" : 't.id = :task_id') . "{$filter}
             ORDER BY t.no_fit_report_id IS NULL, t.started_at, t.id",
            $parameters,
        );
    }

    /**
     * Zárolási és feloldási feladatok.
     *
     * @param list<int>|null $ownerIds
     * @param int|null $taskId NULL: a nyitottak, a legrégebbi elöl; megadva lezárt is lehet
     * @return list<array<string, mixed>>
     */
    public function blockingTasks(?array $ownerIds, ?int $taskId = null): array
    {
        [$filter, $parameters] = self::ownerFilter('t.owner_id', $ownerIds);
        if ($taskId !== null) {
            $parameters['task_id'] = $taskId;
        }

        return $this->all(
            'SELECT t.id, t.task_type AS type, t.status, t.quantity, ' . self::ITEM . ', ' . self::ITEM_DIMENSIONS . ",
                    t.source_location_id, source.barcode AS source, t.target_location_id, target.barcode AS target,
                    t.source_stock_status AS source_status, t.target_stock_status AS target_status,
                    starter.display_name AS started_by, t.started_at AS created_at
             FROM transfer_tasks t
             JOIN items i ON i.id = t.item_id
             JOIN owners w ON w.id = t.owner_id
             JOIN locations source ON source.id = t.source_location_id
             JOIN locations target ON target.id = t.target_location_id
             JOIN users starter ON starter.id = t.started_by
             WHERE t.task_type IN ('BLOCK', 'UNBLOCK') AND "
                . ($taskId === null ? "t.status IN ('PENDING', 'IN_PROGRESS')" : 't.id = :task_id') . "{$filter}
             ORDER BY t.started_at, t.id",
            $parameters,
        );
    }

    /** A tárolt vonalkód pontos egyezésű; a keresésnél a kis- és nagybetű nem számít. @return array{string, array<string, string>} */
    private static function barcodeFilter(?string $search): array
    {
        return $search === null ? ['', []] : [
            ' AND l.barcode COLLATE utf8mb4_0900_as_ci LIKE :barcode',
            ['barcode' => '%' . addcslashes($search, '\\%_') . '%'],
        ];
    }
}
