<?php

declare(strict_types=1);

namespace App\Core;

/** A belépőoldal szerinti felület; belépéskor rögzül. */
enum Surface: string
{
    case Desktop = 'desktop';
    case Mobile = 'mobile';

    /** Ennyi tétlenség után jár le a munkamenet. */
    public function idleSeconds(): int
    {
        return match ($this) {
            self::Desktop => 30 * 60,
            self::Mobile => 60 * 60,
        };
    }

    public function home(): string
    {
        return $this === self::Mobile ? '/m' : '/';
    }

    public function loginPath(): string
    {
        return $this === self::Mobile ? '/m/login' : '/login';
    }

    public function passwordPath(): string
    {
        return $this === self::Mobile ? '/m/password' : '/password';
    }
}
