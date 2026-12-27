<?php

declare(strict_types=1);

namespace App\Core;

use App\Domain\User\Permission;

/** Egy útvonal hozzáférési szabálya. Minden útvonalnak kötelező megadni; alapértelmezés nincs. */
final readonly class Access
{
    /** @param list<Permission> $permissions bármelyik elég; üres: jog nem kell */
    private function __construct(
        public bool $isPublic,
        public array $permissions = [],
        /** Ideiglenes jelszóval is elérhető: csak a jelszócsere és a kilépés. */
        public bool $withTemporaryPassword = false,
        /** Az X-Expected-User fejléc elhagyható: csak a munkamenet saját leírása, amelyből a lap a tényleges felhasználót tudja meg. */
        public bool $withoutExpectedUser = false,
    ) {
    }

    /** Kifejezett kivétel: bejelentkezés nélkül elérhető. */
    public static function public(): self
    {
        return new self(true);
    }

    /** Kifejezett kivétel: minden bejelentkezett felhasználónak jár. */
    public static function authenticated(bool $withTemporaryPassword = false, bool $withoutExpectedUser = false): self
    {
        return new self(
            false,
            withTemporaryPassword: $withTemporaryPassword,
            withoutExpectedUser: $withoutExpectedUser,
        );
    }

    public static function permission(Permission $permission, Permission ...$others): self
    {
        return new self(false, [$permission, ...array_values($others)]);
    }
}
