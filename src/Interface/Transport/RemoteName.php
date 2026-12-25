<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/** A távoli fájlnév megbízhatatlan: csak puszta, útvonalat és vezérlőkaraktert nem tartalmazó név fogadható el. */
final class RemoteName
{
    private const int MAX_BYTES = 255;
    private const string PARTIAL_SUFFIX = '.part';

    public static function isSafe(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..'
            && strlen($name) <= self::MAX_BYTES
            && mb_check_encoding($name, 'UTF-8')
            && preg_match('~[/\\\\\p{C}]~u', $name) === 0;
    }

    public static function assertSafe(string $name): void
    {
        if (!self::isSafe($name)) {
            throw new RemoteFileException('A távoli fájlnév nem megengedett karaktert vagy útvonalat tartalmaz.');
        }
    }

    /** A feltöltés ideiglenes neve; a kiterjesztése eltér, így a fogadó mintájára nem illeszkedik. */
    public static function partial(string $name): string
    {
        self::assertSafe($name . self::PARTIAL_SUFFIX);

        return $name . self::PARTIAL_SUFFIX;
    }
}
