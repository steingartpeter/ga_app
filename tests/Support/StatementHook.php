<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use PDO;
use PDOException;

/**
 * Megfigyeli egy kapcsolat előkészített utasításait. Ezzel a teszt a tranzakció bármely pontján
 * hibát válthat ki vagy megállhat, a tesztelt kód módosítása nélkül.
 */
final class StatementHook
{
    /** @var (Closure(string): void)|null sikeres utasítás után kapja az SQL-t */
    public ?Closure $after = null;

    /** @var list<int> a szerver hibakódjai, például 1213 */
    public array $errors = [];

    public static function attach(PDO $pdo): self
    {
        $hook = new self();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [HookedStatement::class, [$hook]]);

        return $hook;
    }

    public function failed(PDOException $e): void
    {
        $this->errors[] = (int) ($e->errorInfo[1] ?? 0);
    }
}
