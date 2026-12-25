<?php

declare(strict_types=1);

namespace App\Domain\Stock;

/**
 * Egy művelet eredménye. A processed_requests.response mezőben tárolódik, ezért ismételt
 * kérésnél pontosan az eredeti érték olvasható vissza.
 */
final readonly class OperationResult
{
    /**
     * @param int|null $operationId a könyvelt stock_operations sor; NULL, ha nem volt készletmozgás
     * @param int|null $receiptId az inbound_receipts érvényes sora; nullára javított átvételnél a visszakönyvelt soré
     * @param int|null $reversalOperationId a visszakönyvelő művelet; az $operationId ekkor a helyébe lépő átvételé
     * @param int|null $locationId ahová az áru könyvelődött, vagy amelyre a művelet vonatkozott
     */
    public function __construct(
        public int $ownerId,
        public ?int $itemId = null,
        public ?int $quantity = null,
        public ?int $locationId = null,
        public ?int $operationId = null,
        public ?int $taskId = null,
        public ?TaskStatus $taskStatus = null,
        public ?int $reportId = null,
        public ?int $countRequestId = null,
        public ?StockStatus $stockStatus = null,
        public ?int $receiptId = null,
        public ?int $reversalOperationId = null,
    ) {
    }

    /** @return array<string, int|string|null> */
    public function toArray(): array
    {
        return [
            'owner_id' => $this->ownerId,
            'item_id' => $this->itemId,
            'quantity' => $this->quantity,
            'location_id' => $this->locationId,
            'operation_id' => $this->operationId,
            'task_id' => $this->taskId,
            'task_status' => $this->taskStatus?->value,
            'report_id' => $this->reportId,
            'count_request_id' => $this->countRequestId,
            'stock_status' => $this->stockStatus?->value,
            'receipt_id' => $this->receiptId,
            'reversal_operation_id' => $this->reversalOperationId,
        ];
    }

    /** @param array<string, int|string|null> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['owner_id'],
            $data['item_id'],
            $data['quantity'],
            $data['location_id'],
            $data['operation_id'],
            $data['task_id'],
            $data['task_status'] === null ? null : TaskStatus::from($data['task_status']),
            $data['report_id'],
            $data['count_request_id'],
            $data['stock_status'] === null ? null : StockStatus::from($data['stock_status']),
            // A korábban tárolt eredményekben még nincs meg.
            $data['receipt_id'] ?? null,
            $data['reversal_operation_id'] ?? null,
        );
    }
}
