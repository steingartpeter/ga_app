<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

abstract class Repository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param array<string, int|string|null> $parameters */
    protected function execute(string $sql, array $parameters = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement;
    }

    /** @param array<string, int|string|null> $parameters */
    protected function insert(string $sql, array $parameters): int
    {
        $this->execute($sql, $parameters);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, int|string|null> $parameters
     * @return array<string, mixed>|null
     */
    protected function row(string $sql, array $parameters): ?array
    {
        $row = $this->execute($sql, $parameters)->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, int|string|null> $parameters
     * @return list<int>
     */
    protected function ids(string $sql, array $parameters): array
    {
        return array_map(intval(...), $this->execute($sql, $parameters)->fetchAll(PDO::FETCH_COLUMN));
    }
}
