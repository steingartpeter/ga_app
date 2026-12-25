<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

enum PackageStatus: string
{
    case Expected = 'EXPECTED';
    case Arrived = 'ARRIVED';
}
