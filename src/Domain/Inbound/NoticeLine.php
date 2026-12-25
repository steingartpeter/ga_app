<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

/** Avizótétel mennyiségei. */
final readonly class NoticeLine
{
    public function __construct(
        public int $id,
        public bool $isAdvised,
        public int $expected,
        public int $received,
        /** Az átvettből ennyi téves; a készletet a leltár javítja majd. */
        public int $countPending,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            $row['origin'] === 'ADVISED',
            (int) $row['expected_quantity'],
            (int) $row['received_quantity'],
            (int) $row['count_pending_quantity'],
        );
    }

    /** A ténylegesen átvett mennyiség, a leltárra váró tévedés nélkül. */
    public function actual(): int
    {
        return $this->received - $this->countPending;
    }
}
