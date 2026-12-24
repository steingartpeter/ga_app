<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Core\Repository;
use App\Domain\User\Actor;

/** Készletműveletek és mozgássoraik; mindkét tábla csak bővíthető. */
final class OperationRepository extends Repository
{
    public function add(
        int $processedRequestId,
        MovementType $type,
        int $ownerId,
        int $itemId,
        int $quantity,
        Actor $actor,
        MovementNote $note,
    ): int {
        return $this->insert(
            'INSERT INTO stock_operations (processed_request_id, movement_type, owner_id, item_id, quantity,
                 reverses_operation_id, reason_code, reason_text, reference_type, reference_id, user_id)
             VALUES (:processed_request_id, :movement_type, :owner_id, :item_id, :quantity,
                 :reverses_operation_id, :reason_code, :reason_text, :reference_type, :reference_id, :user_id)',
            [
                'processed_request_id' => $processedRequestId,
                'movement_type' => $type->value,
                'owner_id' => $ownerId,
                'item_id' => $itemId,
                'quantity' => $quantity,
                'reverses_operation_id' => $note->reversesOperationId,
                'reason_code' => $note->reasonCode,
                'reason_text' => $note->reasonText,
                'reference_type' => $note->reference?->type,
                'reference_id' => $note->reference?->id,
                'user_id' => $actor->userId,
            ],
        );
    }

    /** @param int $quantity előjeles */
    public function addMovement(
        int $operationId,
        MovementType $type,
        int $ownerId,
        int $itemId,
        int $locationId,
        StockStatus $status,
        int $quantity,
    ): void {
        $this->execute(
            'INSERT INTO stock_movements (operation_id, movement_type, owner_id, item_id, location_id, stock_status, quantity)
             VALUES (:operation_id, :movement_type, :owner_id, :item_id, :location_id, :stock_status, :quantity)',
            [
                'operation_id' => $operationId,
                'movement_type' => $type->value,
                'owner_id' => $ownerId,
                'item_id' => $itemId,
                'location_id' => $locationId,
                'stock_status' => $status->value,
                'quantity' => $quantity,
            ],
        );
    }
}
