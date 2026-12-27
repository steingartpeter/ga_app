<?php

declare(strict_types=1);

namespace App\Domain\User;

use DateTimeImmutable;

/** A belépési számláló egy zárolt sora. */
final readonly class LoginAttempt
{
    /** @param list<int> $failureTimes a cím hibáinak ideje ezredmásodpercben; névnél üres */
    public function __construct(
        public int $failedCount,
        public array $failureTimes,
        public DateTimeImmutable $lastFailureAt,
        public ?DateTimeImmutable $lockedUntil,
    ) {
    }
}
