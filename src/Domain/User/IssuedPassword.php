<?php

declare(strict_types=1);

namespace App\Domain\User;

use DateTimeImmutable;
use SensitiveParameter;

/** A frissen kiadott ideiglenes jelszó. Egyszer olvasható: a rendszer csak a lenyomatát tárolja. */
final readonly class IssuedPassword
{
    public function __construct(
        public int $userId,
        #[SensitiveParameter] public string $password,
        public DateTimeImmutable $expiresAt,
    ) {
    }
}
