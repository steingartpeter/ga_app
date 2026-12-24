<?php

declare(strict_types=1);

namespace Tests\Support;

use PDOException;
use PDOStatement;

final class HookedStatement extends PDOStatement
{
    protected function __construct(private readonly StatementHook $hook)
    {
    }

    public function execute(?array $params = null): bool
    {
        try {
            $result = parent::execute($params);
        } catch (PDOException $e) {
            $this->hook->failed($e);
            throw $e;
        }
        if ($this->hook->after !== null) {
            ($this->hook->after)($this->queryString);
        }

        return $result;
    }
}
