<?php

declare(strict_types=1);

namespace App\Domain\User;

use SensitiveParameter;

/** A jelszóellenőrzéshez olvasott felhasználó. Válaszba és naplóba nem kerülhet. */
final readonly class Credentials
{
    public function __construct(public User $user, #[SensitiveParameter] public string $passwordHash)
    {
    }
}
