<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/** Egy távoli mappa listája. */
final readonly class RemoteListing
{
    /** Ennyi bájt névnél hosszabb lista csonkolódik: a méretét a partner szabja meg, a memóriánkat ne. */
    public const int MAX_BYTES = 1024 * 1024;

    /** @param list<string> $names ellenőrizetlen nevek, almappa is lehet köztük */
    public function __construct(
        public array $names,
        /** Hamis, ha a mappában a felsoroltaknál több fájl áll. */
        public bool $isComplete,
    ) {
    }
}
