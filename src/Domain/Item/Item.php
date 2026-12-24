<?php

declare(strict_types=1);

namespace App\Domain\Item;

final readonly class Item
{
    public function __construct(
        public int $id,
        public int $ownerId,
        public string $itemNumber,
        public string $name,
        public ?string $barcode,
        public ItemStatus $status,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['owner_id'],
            $row['item_number'],
            $row['name'],
            $row['barcode'],
            ItemStatus::from($row['status']),
        );
    }
}
