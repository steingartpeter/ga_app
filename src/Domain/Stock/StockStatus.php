<?php

declare(strict_types=1);

namespace App\Domain\Stock;

enum StockStatus: string
{
    case Available = 'AVAILABLE';
    case Damaged = 'DAMAGED';
    case OnHold = 'ON_HOLD';
}
