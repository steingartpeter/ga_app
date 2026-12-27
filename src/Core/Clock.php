<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;

/** A lejáratok és zárolások órája; a tesztek várakozás nélkül léptethetik. */
interface Clock
{
    /** UTC szerinti idő. */
    public function now(): DateTimeImmutable;
}
