<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

final readonly class InboundFile
{
    public function __construct(
        public int $id,
        public int $channelId,
        public string $originalName,
        public string $storedName,
        public string $sha256,
        public InboundFileStatus $status,
        /** A megkezdett feldolgozások száma; a hibák próbálkozásonként tárolódnak. */
        public int $attemptCount,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['channel_id'],
            $row['original_name'],
            $row['stored_name'],
            $row['sha256'],
            InboundFileStatus::from($row['status']),
            (int) $row['attempt_count'],
        );
    }
}
