<?php

declare(strict_types=1);

namespace App\Domain\Stock\Gateway;

use App\Domain\Stock\StockStatus;

/** Egy korábbi átvétel adatai a javításához; a hely és az állapot a könyvelt mozgásé. */
final readonly class PackageReceipt
{
    public function __construct(
        public int $id,
        public int $packageId,
        public int $ownerId,
        public int $itemId,
        public int $operationId,
        public int $quantity,
        public int $locationId,
        public StockStatus $status,
    ) {
    }
}
