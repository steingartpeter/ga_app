<?php

declare(strict_types=1);

namespace App\Domain\User;

/** Egy előre hibásnak elszámolt próbálkozás. */
final readonly class Reservation
{
    public function __construct(
        public string $usernameHash,
        public string $addressHash,
        /** Ezredmásodperc; ezt a bejegyzést veszi vissza a siker a cím számlálójából. */
        public int $time,
        /** Ezzel a próbálkozással a név zárolódott. */
        public bool $locks,
        /** Ezzel a próbálkozással telt be a cím korlátja. */
        public bool $fillsAddress,
    ) {
    }
}
