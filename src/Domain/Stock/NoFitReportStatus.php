<?php

declare(strict_types=1);

namespace App\Domain\Stock;

enum NoFitReportStatus: string
{
    case Open = 'OPEN';
    case Resolved = 'RESOLVED';
    case Cancelled = 'CANCELLED';
}
