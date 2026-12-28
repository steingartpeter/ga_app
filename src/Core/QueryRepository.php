<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

/** Megjelenítendő listák lekérdezése, tulajdonosi szűréssel; az időpontok ISO UTC alakban. */
abstract class QueryRepository extends Repository
{
    /** @param array<string, int|string> $parameters @return list<array<string, mixed>> */
    protected function all(string $sql, array $parameters): array
    {
        return UtcTime::rowsToIso($this->execute($sql, $parameters)->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param list<int>|null $ownerIds @return array{string, array<string, int>} „ AND …” feltétel és paraméterei */
    protected static function ownerFilter(string $column, ?array $ownerIds, string $name = 'owner'): array
    {
        if ($ownerIds === null) {
            return ['', []];
        }
        [$list, $parameters] = self::inList($name, $ownerIds);

        return [" AND {$column} IN ({$list})", $parameters];
    }
}
