<?php

declare(strict_types=1);

namespace App\Domain\Location;

final readonly class Location
{
    public function __construct(
        public int $id,
        public string $barcode,
        public LocationType $type,
        public LocationStatus $status,
        public ?int $ownerId,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            $row['barcode'],
            LocationType::from($row['type']),
            LocationStatus::from($row['status']),
            $row['owner_id'] === null ? null : (int) $row['owner_id'],
        );
    }
}
