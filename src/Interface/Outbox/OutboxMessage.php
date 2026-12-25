<?php

declare(strict_types=1);

namespace App\Interface\Outbox;

/** Egy kimenő sor. A fájlnév és a tartalom a létrehozása után nem változik. */
final readonly class OutboxMessage
{
    public function __construct(
        public int $id,
        public int $ownerId,
        public string $fileName,
        public string $content,
        public OutboxStatus $status,
        /** A megkezdett küldések száma az utolsó újraindítás óta. */
        public int $attemptCount,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['owner_id'],
            $row['file_name'],
            $row['content'],
            OutboxStatus::from($row['status']),
            (int) $row['attempt_count'],
        );
    }
}
