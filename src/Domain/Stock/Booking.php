<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\User\Actor;

/** Egy könyvelendő készletművelet közös adatai. */
final readonly class Booking
{
    public function __construct(
        public int $processedRequestId,
        public Actor $actor,
        public MovementType $type,
        public int $quantity,
        public MovementNote $note = new MovementNote(),
    ) {
    }
}
