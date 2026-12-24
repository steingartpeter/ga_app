<?php

declare(strict_types=1);

namespace App\Domain\Stock;

final readonly class StockRow
{
    public function __construct(
        public int $id,
        public int $ownerId,
        public int $itemId,
        public int $locationId,
        public StockStatus $status,
        public int $quantity,
        public int $reservedQuantity,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['owner_id'],
            (int) $row['item_id'],
            (int) $row['location_id'],
            StockStatus::from($row['stock_status']),
            (int) $row['quantity'],
            (int) $row['reserved_quantity'],
        );
    }

    public function free(): int
    {
        return $this->quantity - $this->reservedQuantity;
    }
}
