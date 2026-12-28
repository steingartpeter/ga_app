<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;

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
        /** Az átvételi zóna; az átállás előtt átvett kollinál NULL. */
        public ?int $zoneLocationId,
        public ?int $doneBy,
        /** UTC. */
        public ?string $doneAt,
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
            $row['zone_location_id'] === null ? null : (int) $row['zone_location_id'],
            $row['done_by'] === null ? null : (int) $row['done_by'],
            $row['done_at'],
        );
    }

    /** Csak kipakolásra váró kolliból lehet betárolni. */
    public function assertArrived(): void
    {
        if ($this->status === PackageStatus::Expected) {
            throw new ConflictException(
                ErrorCode::PackageNotArrived,
                "A(z) {$this->number} kolli átvételét előbb a kolli beolvasásával kell igazolni.",
                ['package_id' => $this->id],
            );
        }
        $this->assertNotDone();
    }

    public function assertNotDone(): void
    {
        if ($this->status === PackageStatus::Done) {
            throw new ConflictException(
                ErrorCode::PackageDone,
                "A(z) {$this->number} kolli már kész. Ha maradt benne áru, a kipakolása előbb újra megnyitandó.",
                ['package_id' => $this->id],
            );
        }
    }

    /** @param list<array{item_number: string, report_id: int, transfer_id: int|null}> $open */
    public static function assertNoOpenNoFit(array $open): void
    {
        if ($open !== []) {
            $numbers = implode(', ', array_unique(array_column($open, 'item_number')));
            throw new ConflictException(
                ErrorCode::PackageHasOpenNoFit,
                "A kollihoz nyitott „nem fér el” jelzés vagy abból indult áthelyezés tartozik ({$numbers}). "
                . 'Előbb azt kell lezárni.',
                ['items' => $open],
            );
        }
    }
}
