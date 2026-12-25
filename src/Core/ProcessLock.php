<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Cron-folyamat zárja: ugyanazon az adatbázison egyszerre egy példány futhat, akár több gépről is.
 * A zár a kapcsolathoz tartozik, ezért megszakadt folyamat után magától feloldódik.
 */
final class ProcessLock extends Repository
{
    public function acquire(string $name): bool
    {
        // A GET_LOCK neve a teljes szerveren közös, ezért az adatbázis nevét is tartalmazza.
        $row = $this->row(
            'SELECT GET_LOCK(CONCAT(:name, SHA1(DATABASE())), 0) AS locked',
            ['name' => "{$name}:"],
        );

        return (int) ($row['locked'] ?? 0) === 1;
    }

    public function release(string $name): void
    {
        $this->row('SELECT RELEASE_LOCK(CONCAT(:name, SHA1(DATABASE()))) AS released', ['name' => "{$name}:"]);
    }
}
