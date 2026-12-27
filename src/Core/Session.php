<?php

declare(strict_types=1);

namespace App\Core;

use SensitiveParameter;

/** Egy bejelentkezett munkamenet. Jogot nem tárol: azt minden kérés az adatbázisból olvassa. Az idők másodpercben. */
final readonly class Session
{
    public function __construct(
        #[SensitiveParameter] public string $id,
        public int $userId,
        public int $securityVersion,
        public Surface $surface,
        public int $loggedInAt,
        public int $lastActivityAt,
    ) {
    }
}
