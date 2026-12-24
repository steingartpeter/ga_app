<?php

declare(strict_types=1);

namespace App\Domain\Location;

enum LocationType: string
{
    case Receiving = 'RECEIVING';
    case Storage = 'STORAGE';
    case Packing = 'PACKING';
    case Shipping = 'SHIPPING';
    case Blocked = 'BLOCKED';

    public function label(): string
    {
        return match ($this) {
            self::Receiving => 'átvételi',
            self::Storage => 'standard',
            self::Packing => 'csomagoló',
            self::Shipping => 'kiszállítási',
            self::Blocked => 'zárolt áru',
        };
    }
}
