<?php

declare(strict_types=1);

namespace App\Domain\Stock;

enum CountReason: string
{
    case TransferDifference = 'TRANSFER_DIFFERENCE';
    case LocationNotEmpty = 'LOCATION_NOT_EMPTY';
    case ReceiptError = 'RECEIPT_ERROR';
}
