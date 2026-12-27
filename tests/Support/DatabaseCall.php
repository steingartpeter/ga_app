<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;

/** Külön folyamatnak átadható művelet, amely nem a Services egyik metódusa. */
interface DatabaseCall
{
    public function run(PDO $pdo): mixed;
}
