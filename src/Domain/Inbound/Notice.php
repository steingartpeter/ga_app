<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;

/** Avizó: egy szállítmány egy tulajdonosra eső része. */
final readonly class Notice
{
    public function __construct(
        public int $id,
        public int $shipmentId,
        public string $shipmentNumber,
        public int $ownerId,
        public NoticeStatus $status,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['shipment_id'],
            $row['shipment_number'],
            (int) $row['owner_id'],
            NoticeStatus::from($row['status']),
        );
    }

    public function assertStatus(NoticeStatus ...$allowed): void
    {
        if (!in_array($this->status, $allowed, true)) {
            throw new ConflictException(
                ErrorCode::NoticeStatusNotAllowed,
                $this->status->explanation(),
                ['notice_id' => $this->id, 'status' => $this->status->value],
            );
        }
    }
}
