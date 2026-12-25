<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

/** Átvételkor talált, a törzsben nem szereplő áru jelzése. */
final readonly class UnknownGoods
{
    public function __construct(
        public int $id,
        public int $noticeId,
        public int $ownerId,
        public ?int $packageId,
        public bool $isOpen,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['notice_id'],
            (int) $row['owner_id'],
            $row['package_id'] === null ? null : (int) $row['package_id'],
            $row['status'] === 'OPEN',
        );
    }
}
