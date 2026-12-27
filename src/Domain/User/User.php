<?php

declare(strict_types=1);

namespace App\Domain\User;

use DateTimeImmutable;

/** Egy felhasználó adatai. A jelszó lenyomata szándékosan nincs benne: az csak a Credentials része. */
final readonly class User
{
    public function __construct(
        public int $id,
        public string $username,
        public string $displayName,
        public UserStatus $status,
        /** Csak ideiglenes jelszónál kitöltött. */
        public ?DateTimeImmutable $passwordExpiresAt,
        public int $securityVersion,
        public int $rowVersion,
        public ?DateTimeImmutable $lastLoginAt,
    ) {
    }

    public function hasTemporaryPassword(): bool
    {
        return $this->passwordExpiresAt !== null;
    }

    /** Aktív, és ha a jelszava ideiglenes, az még érvényes. */
    public function mayLogIn(DateTimeImmutable $now): bool
    {
        return $this->status === UserStatus::Active
            && ($this->passwordExpiresAt === null || $now < $this->passwordExpiresAt);
    }
}
