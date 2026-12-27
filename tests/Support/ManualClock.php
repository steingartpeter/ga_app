<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Clock;
use DateTimeImmutable;
use DateTimeZone;

/** Csak a teszt lépteti; a valós időből indul, hogy a külön folyamatok órájával is összeérjen. */
final class ManualClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct()
    {
        $this->now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(string $interval): void
    {
        $this->now = $this->now->modify("+{$interval}");
    }
}
