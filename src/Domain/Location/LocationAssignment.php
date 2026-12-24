<?php

declare(strict_types=1);

namespace App\Domain\Location;

final readonly class LocationAssignment
{
    public function __construct(
        public int $id,
        public int $ownerId,
        public int $itemId,
        public int $locationId,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self((int) $row['id'], (int) $row['owner_id'], (int) $row['item_id'], (int) $row['location_id']);
    }
}
