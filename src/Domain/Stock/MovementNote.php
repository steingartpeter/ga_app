<?php

declare(strict_types=1);

namespace App\Domain\Stock;

/** A készletművelet kiegészítő adatai: hivatkozás, ok, visszakönyvelt művelet. */
final readonly class MovementNote
{
    public function __construct(
        public ?Reference $reference = null,
        public ?string $reasonCode = null,
        public ?string $reasonText = null,
        public ?int $reversesOperationId = null,
    ) {
    }
}
