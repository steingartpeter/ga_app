<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;
use DateTimeZone;

/** A DATETIME(3) oszlopok, a JSON válaszok és a PHP időpontjainak átalakítása; mindegyik UTC. */
final class UtcTime
{
    public static function toDatabase(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    public static function fromDatabase(?string $value): ?DateTimeImmutable
    {
        return $value === null ? null : new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    /**
     * Lekérdezés sorai a JSON válaszhoz. Az időpont oszlopok neve mindig _at vagy _until végű; a kizárólag dátumot
     * tartalmazók neve nem az, ezért változatlanok maradnak.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function rowsToIso(array $rows): array
    {
        foreach ($rows as &$row) {
            foreach ($row as $column => $value) {
                if (preg_match('/_(at|until)\z/', $column) === 1) {
                    $row[$column] = self::toIso(self::fromDatabase($value));
                }
            }
        }

        return $rows;
    }

    public static function toIso(?DateTimeImmutable $time): ?string
    {
        return $time?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
