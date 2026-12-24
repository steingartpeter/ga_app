<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Core\Repository;

final class NoFitReportRepository extends Repository
{
    private const string SELECT = 'SELECT id, owner_id, item_id, receiving_location_id, standard_location_id, quantity, status
        FROM no_fit_reports';

    public function find(int $id): ?NoFitReport
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id', ['id' => $id]);

        return $row === null ? null : NoFitReport::fromRow($row);
    }

    public function lock(int $id): ?NoFitReport
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id FOR UPDATE', ['id' => $id]);

        return $row === null ? null : NoFitReport::fromRow($row);
    }

    public function lockOpenForItem(int $itemId): ?NoFitReport
    {
        $row = $this->row(self::SELECT . ' WHERE open_item_id = :item_id FOR UPDATE', ['item_id' => $itemId]);

        return $row === null ? null : NoFitReport::fromRow($row);
    }

    public function add(
        int $ownerId,
        int $itemId,
        int $receivingLocationId,
        int $standardLocationId,
        int $quantity,
        int $userId,
    ): int {
        return $this->insert(
            'INSERT INTO no_fit_reports
                 (owner_id, item_id, receiving_location_id, standard_location_id, quantity, reported_by)
             VALUES (:owner_id, :item_id, :receiving_location_id, :standard_location_id, :quantity, :reported_by)',
            [
                'owner_id' => $ownerId,
                'item_id' => $itemId,
                'receiving_location_id' => $receivingLocationId,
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
