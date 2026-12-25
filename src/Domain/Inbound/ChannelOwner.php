<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

/** A csatornán engedélyezett tulajdonos. */
final readonly class ChannelOwner
{
    public function __construct(
        public int $ownerId,
        /** A fájlban álló beszállító-azonosító. */
        public string $externalCode,
        /** A mi azonosítónk a beszállítónál; NULL esetén nem ellenőrzött. */
        public ?string $customerNumber,
    ) {
    }
}
