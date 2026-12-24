<?php

declare(strict_types=1);

namespace App\Domain\Item;

enum ItemStatus: string
{
    case Active = 'ACTIVE';
    case PhasingOut = 'PHASING_OUT';
    case Discontinued = 'DISCONTINUED';

    public function canChangeTo(self $target): bool
    {
        return match ($this) {
            self::Active => $target === self::PhasingOut,
            self::PhasingOut => $target !== self::PhasingOut,
            self::Discontinued => $target === self::Active,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Active => 'aktív',
            self::PhasingOut => 'kifutó',
            self::Discontinued => 'kivezetett',
        };
    }
}
