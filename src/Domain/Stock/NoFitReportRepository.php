<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Core\Repository;
use PDO;

final class NoFitReportRepository extends Repository
{
    private const string SELECT = 'SELECT id, owner_id, item_id, package_id, standard_location_id, quantity, status
        FROM no_fit_reports';

    public function find(int $id): ?NoFitReport
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id', ['id' => $id]);

        return $row === null ? null : NoFitReport::fromRow($row);
    }

    /** Zárolás nélkül, csak megjelenítéshez. @param list<int> $itemIds @return list<NoFitReport> */
    public function findOpenForItems(array $itemIds): array
    {
        [$list, $parameters] = self::inList('item', $itemIds);

        return array_map(
            NoFitReport::fromRow(...),
            $this->execute(self::SELECT . " WHERE open_item_id IN ({$list})", $parameters)->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    public function lockOpenForItem(int $itemId): ?NoFitReport
    {
        $row = $this->row(self::SELECT . ' WHERE open_item_id = :item_id FOR UPDATE', ['item_id' => $itemId]);

        return $row === null ? null : NoFitReport::fromRow($row);
    }

    /**
     * Az avizó kollijainak nyitott jelzései, és azok, amelyekből indult áthelyezés még nyitott. Az avizó zárolása után új
     * jelzés nem jöhet létre; a közben lezáruló legfeljebb ismételhető elutasítást okoz.
     *
     * @param int|null $packageId csak ezé a kollié
     * @return list<array{item_number: string, report_id: int, transfer_id: int|null}>
     */
    public function openOnNotice(int $noticeId, ?int $packageId = null): array
    {
        return $this->execute(
            "SELECT i.item_number, r.id AS report_id, t.id AS transfer_id
             FROM inbound_packages p
             JOIN no_fit_reports r ON r.package_id = p.id
             JOIN items i ON i.id = r.item_id
             LEFT JOIN transfer_tasks t ON t.no_fit_report_id = r.id AND t.status IN ('PENDING', 'IN_PROGRESS')
             WHERE p.notice_id = :notice_id AND (r.status = 'OPEN' OR t.id IS NOT NULL)"
            . ($packageId === null ? '' : ' AND p.id = :package_id') . ' ORDER BY r.id',
            ['notice_id' => $noticeId] + ($packageId === null ? [] : ['package_id' => $packageId]),
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function add(
        int $ownerId,
        int $itemId,
        int $packageId,
        int $standardLocationId,
        int $quantity,
        int $userId,
    ): int {
        return $this->insert(
            'INSERT INTO no_fit_reports
                 (owner_id, item_id, package_id, standard_location_id, quantity, reported_by)
             VALUES (:owner_id, :item_id, :package_id, :standard_location_id, :quantity, :reported_by)',
            [
                'owner_id' => $ownerId,
                'item_id' => $itemId,
                'package_id' => $packageId,
                'standard_location_id' => $standardLocationId,
                'quantity' => $quantity,
                'reported_by' => $userId,
            ],
        );
    }

    public function close(int $id, NoFitReportStatus $status, int $userId): void
    {
        $this->execute(
            'UPDATE no_fit_reports SET status = :status, closed_by = :closed_by, closed_at = UTC_TIMESTAMP(3)
             WHERE id = :id',
            ['status' => $status->value, 'closed_by' => $userId, 'id' => $id],
        );
    }

    public function reopen(int $id): void
    {
        $this->execute(
            "UPDATE no_fit_reports SET status = 'OPEN', closed_by = NULL, closed_at = NULL WHERE id = :id",
            ['id' => $id],
        );
    }
}
