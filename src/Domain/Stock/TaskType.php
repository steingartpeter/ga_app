<?php

declare(strict_types=1);

namespace App\Domain\Stock;

enum TaskType: string
{
    case Full = 'FULL';
    case Block = 'BLOCK';
    case Unblock = 'UNBLOCK';
}
