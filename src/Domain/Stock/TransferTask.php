<?php

declare(strict_types=1);

namespace App\Domain\Stock;

/** Teljes áthelyezés, zárolás vagy feloldás feladata. */
final readonly class TransferTask
{
    public function __construct(
        public int $id,
        public TaskType $type,
        public int $ownerId,
        public int $itemId,
        public int $sourceLocationId,
        public int $targetLocationId,
        public ?int $previousTargetLocationId,
        public StockStatus $sourceStockStatus,
        public StockStatus $targetStockStatus,
        public int $quantity,
        public TaskStatus $status,
        public ?int $noFitReportId,
        public ?int $putawayOperationId,
        public ?int $outstandingLocationId,
        public ?int $outstandingQuantity,
        public ?int $executorId,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $int = static fn (string $column): ?int => $row[$column] === null ? null : (int) $row[$column];

        return new self(
            (int) $row['id'],
            TaskType::from($row['task_type']),
            (int) $row['owner_id'],
            (int) $row['item_id'],
            (int) $row['source_location_id'],
            (int) $row['target_location_id'],
            $int('previous_target_location_id'),
            StockStatus::from($row['source_stock_status']),
            StockStatus::from($row['target_stock_status']),
            (int) $row['quantity'],
            TaskStatus::from($row['status']),
            $int('no_fit_report_id'),
            $int('putaway_operation_id'),
            $int('outstanding_location_id'),
            $int('outstanding_quantity'),
            $int('executor_id'),
        );
    }

    /** @return list<int> minden tárhely, amelyet a feladat használ vagy véd */
    public function locationIds(): array
    {
        return array_values(array_filter([
            $this->sourceLocationId,
            $this->targetLocationId,
            $this->previousTargetLocationId,
            $this->outstandingLocationId,
        ], static fn (?int $id): bool => $id !== null));
    }

    /** Standard helyet foglal: célhelyként vagy még nem ellenőrzött korábbi célhelyként. */
    public function holdsTarget(int $locationId): bool
    {
        return $this->targetLocationId === $locationId || $this->previousTargetLocationId === $locationId;
    }
}
