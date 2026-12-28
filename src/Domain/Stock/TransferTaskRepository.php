<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Core\Repository;
use PDO;

final class TransferTaskRepository extends Repository
{
    private const string SELECT = 'SELECT id, task_type, owner_id, item_id, source_location_id, target_location_id,
            previous_target_location_id, source_stock_status, target_stock_status, quantity, status,
            no_fit_report_id, executor_id
        FROM transfer_tasks';
    private const string OPEN_AT_LOCATION = " WHERE status IN ('PENDING', 'IN_PROGRESS')
               AND (source_location_id = :source OR target_location_id = :target
                    OR previous_target_location_id = :previous)
             ORDER BY id";

    public function find(int $id): ?TransferTask
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id', ['id' => $id]);

        return $row === null ? null : TransferTask::fromRow($row);
    }

    public function lock(int $id): ?TransferTask
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id FOR UPDATE', ['id' => $id]);

        return $row === null ? null : TransferTask::fromRow($row);
    }

    /** Zárolás nélkül, csak megjelenítéshez. @param list<int> $itemIds @return list<TransferTask> azonosító szerint */
    public function findOpenForItems(array $itemIds): array
    {
        [$list, $parameters] = self::inList('item', $itemIds);

        return array_map(TransferTask::fromRow(...), $this->execute(
            self::SELECT . " WHERE item_id IN ({$list}) AND status IN ('PENDING', 'IN_PROGRESS') ORDER BY id",
            $parameters,
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Zárolás nélkül, csak megjelenítéshez. @return list<TransferTask> azonosító szerint */
    public function findOpenForLocation(int $locationId): array
    {
        return array_map(TransferTask::fromRow(...), $this->execute(
            self::SELECT . self::OPEN_AT_LOCATION,
            ['source' => $locationId, 'target' => $locationId, 'previous' => $locationId],
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    /** A feladatot megkezdő dolgozó megjelenített neve. */
    public function executorName(int $id): ?string
    {
        return $this->row(
            'SELECT u.display_name FROM transfer_tasks t JOIN users u ON u.id = t.executor_id WHERE t.id = :id',
            ['id' => $id],
        )['display_name'] ?? null;
    }

    /** @return list<int> */
    public function openIdsForItem(int $ownerId, int $itemId): array
    {
        return $this->ids(
            "SELECT id FROM transfer_tasks
             WHERE owner_id = :owner_id AND item_id = :item_id AND status IN ('PENDING', 'IN_PROGRESS')",
            ['owner_id' => $ownerId, 'item_id' => $itemId],
        );
    }

    /** @return list<int> a helyet bármilyen szerepben használó nyitott feladatok */
    public function openIdsForLocation(int $locationId): array
    {
        return $this->ids(
            'SELECT id FROM transfer_tasks' . self::OPEN_AT_LOCATION,
            ['source' => $locationId, 'target' => $locationId, 'previous' => $locationId],
        );
    }

    /** @param int|null $reportId a „nem fér el” jelzés, amelynek rendezése elindította */
    public function add(
        TaskType $type,
        int $ownerId,
        int $itemId,
        int $sourceLocationId,
        int $targetLocationId,
        StockStatus $sourceStatus,
        StockStatus $targetStatus,
        int $quantity,
        int $userId,
        ?int $reportId = null,
        bool $unblockToNewPart = false,
    ): int {
        return $this->insert(
            'INSERT INTO transfer_tasks (task_type, owner_id, item_id, source_location_id, target_location_id,
                 source_stock_status, target_stock_status, unblock_to_new_part, quantity, started_by,
                 no_fit_report_id)
             VALUES (:task_type, :owner_id, :item_id, :source_location_id, :target_location_id,
                 :source_stock_status, :target_stock_status, :unblock_to_new_part, :quantity, :started_by,
                 :no_fit_report_id)',
            [
                'task_type' => $type->value,
                'owner_id' => $ownerId,
                'item_id' => $itemId,
                'source_location_id' => $sourceLocationId,
                'target_location_id' => $targetLocationId,
                'source_stock_status' => $sourceStatus->value,
                'target_stock_status' => $targetStatus->value,
                'unblock_to_new_part' => (int) $unblockToNewPart,
                'quantity' => $quantity,
                'started_by' => $userId,
                'no_fit_report_id' => $reportId,
            ],
        );
    }

    /** Felvétel vagy átvétel másik dolgozótól; az első felvétel ideje megmarad. */
    public function pickUp(int $id, int $userId): void
    {
        $this->execute(
            "UPDATE transfer_tasks
             SET status = 'IN_PROGRESS', executor_id = :executor_id, picked_up_at = COALESCE(picked_up_at, UTC_TIMESTAMP(3))
             WHERE id = :id",
            ['executor_id' => $userId, 'id' => $id],
        );
    }

    public function changeTarget(int $id, int $targetLocationId, ?int $previousTargetLocationId): void
    {
        $this->execute(
            'UPDATE transfer_tasks SET target_location_id = :target, previous_target_location_id = :previous WHERE id = :id',
            ['target' => $targetLocationId, 'previous' => $previousTargetLocationId, 'id' => $id],
        );
    }

    public function clearPreviousTarget(int $id): void
    {
        $this->execute('UPDATE transfer_tasks SET previous_target_location_id = NULL WHERE id = :id', ['id' => $id]);
    }

    /** Külön felvétel nélküli feladatnál (zárolás, feloldás) az igazoló a végrehajtó. */
    public function complete(int $id, int $userId, ?int $foundQuantity = null): void
    {
        $this->execute(
            "UPDATE transfer_tasks
             SET status = 'COMPLETED',
                 executor_id = COALESCE(executor_id, :executor_id),
                 picked_up_at = COALESCE(picked_up_at, UTC_TIMESTAMP(3)),
                 found_quantity = :found_quantity,
                 closed_by = :closed_by,
                 closed_at = UTC_TIMESTAMP(3)
             WHERE id = :id",
            ['executor_id' => $userId, 'found_quantity' => $foundQuantity, 'closed_by' => $userId, 'id' => $id],
        );
    }

    public function cancel(int $id, int $userId): void
    {
        $this->execute(
            "UPDATE transfer_tasks SET status = 'CANCELLED', closed_by = :closed_by, closed_at = UTC_TIMESTAMP(3)
             WHERE id = :id",
            ['closed_by' => $userId, 'id' => $id],
        );
    }
}
