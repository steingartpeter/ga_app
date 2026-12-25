<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Core\Repository;

final class CountRequestRepository extends Repository
{
    public function add(
        int $ownerId,
        int $locationId,
        int $itemId,
        CountReason $reason,
        ?int $taskId,
        int $userId,
        ?int $receiptId = null,
    ): int {
        return $this->insert(
            'INSERT INTO count_requests (owner_id, location_id, item_id, reason_code, transfer_task_id,
                 inbound_receipt_id, requested_by)
             VALUES (:owner_id, :location_id, :item_id, :reason_code, :transfer_task_id,
                 :inbound_receipt_id, :requested_by)',
            [
                'owner_id' => $ownerId,
                'location_id' => $locationId,
                'item_id' => $itemId,
                'reason_code' => $reason->value,
                'transfer_task_id' => $taskId,
                'inbound_receipt_id' => $receiptId,
                'requested_by' => $userId,
            ],
        );
    }
}
