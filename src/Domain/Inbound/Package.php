<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

/** Kolli. */
final readonly class Package
{
    public function __construct(
        public int $id,
        public int $noticeId,
        public int $ownerId,
        public string $number,
        public PackageStatus $status,
        public ?int $arrivedBy,
        /** UTC. */
        public ?string $arrivedAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['notice_id'],
            (int) $row['owner_id'],
            $row['package_number'],
            PackageStatus::from($row['status']),
            $row['arrived_by'] === null ? null : (int) $row['arrived_by'],
            $row['arrived_at'],
        );
    }
}
