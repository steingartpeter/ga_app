<?php

declare(strict_types=1);

namespace App\Domain\Location;

enum LocationStatus: string
{
    case Active = 'ACTIVE';
    case Locked = 'LOCKED';
    case Counting = 'COUNTING';
    case Inactive = 'INACTIVE';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'aktív',
            self::Locked => 'lezárva',
            self::Counting => 'leltár alatt',
            self::Inactive => 'inaktív',
        };
    }
}
