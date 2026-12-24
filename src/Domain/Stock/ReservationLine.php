<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Shared\Input;

final readonly class ReservationLine
{
    public function __construct(
        public int $itemId,
        public int $quantity,
    ) {
        Input::assertQuantity($quantity);
    }
}
