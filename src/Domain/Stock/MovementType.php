<?php

declare(strict_types=1);

namespace App\Domain\Stock;

/** Az itt megvalósított mozgástípusok; a PICK, SHIP és COUNT_ADJUST a saját moduljával kerül be. */
enum MovementType: string
{
    case Receipt = 'RECEIPT';
    case Putaway = 'PUTAWAY';
    case Transfer = 'TRANSFER';
    case Block = 'BLOCK';
    case Unblock = 'UNBLOCK';
    case Scrap = 'SCRAP';
    case Reversal = 'REVERSAL';
}
