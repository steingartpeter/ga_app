<?php

declare(strict_types=1);

namespace App\Domain\Stock;

enum TaskStatus: string
{
    case Pending = 'PENDING';
    case InProgress = 'IN_PROGRESS';
    case Completed = 'COMPLETED';
    case Cancelled = 'CANCELLED';

    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::InProgress;
    }
}
