<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

enum PackageStatus: string
{
    case Expected = 'EXPECTED';
    /** Átvéve, kipakolásra vár. */
    case Arrived = 'ARRIVED';
    /** Kipakolva; a hiánya és a többlete a tételein látszik. */
    case Done = 'DONE';
}
