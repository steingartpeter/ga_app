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
        /** A standard hely kijelöléséig hiányozhat. */
        public ?ItemDimensions $dimensions = null,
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
            $row['length_mm'] === null ? null : new ItemDimensions(
                (int) $row['length_mm'],
                (int) $row['width_mm'],
                (int) $row['height_mm'],
                (int) $row['weight_g'],
            ),
        );
    }
}
