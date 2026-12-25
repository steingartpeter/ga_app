<?php

declare(strict_types=1);

namespace App\Interface\Parser;

/**
 * Az értelmezés eredménye. Hiba mellett is tartalmazza az olvasható részt, hogy a törzsadat-ellenőrzés ugyanabban
 * a menetben a többi hibát is megtalálja; avizó csak hibátlan listából készülhet.
 */
final readonly class ColliList
{
    /**
     * @param list<ColliPackage> $packages a fájl sorrendjében; szerkezeti hibánál üres
     * @param list<FileError> $errors
     */
    public function __construct(
        public array $packages,
        public array $errors,
    ) {
    }
}
