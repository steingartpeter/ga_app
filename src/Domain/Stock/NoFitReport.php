<?php

declare(strict_types=1);

namespace App\Domain\Stock;

final readonly class NoFitReport
{
    public function __construct(
        public int $id,
        public int $ownerId,
        public int $itemId,
        /** NULL: a jelzés a kollihoz kötés bevezetése előtti, lezárt. */
        public ?int $packageId,
        public int $standardLocationId,
        public int $quantity,
        public NoFitReportStatus $status,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['owner_id'],
            (int) $row['item_id'],
            $row['package_id'] === null ? null : (int) $row['package_id'],
            (int) $row['standard_location_id'],
            (int) $row['quantity'],
            NoFitReportStatus::from($row['status']),
        );
    }
}
