<?php

declare(strict_types=1);

namespace App\Domain\User;

/** A kérést küldő, bejelentkezett felhasználó, az adott kérésnél az adatbázisból kiolvasott jogokkal. */
final readonly class CurrentUser
{
    public function __construct(public User $user, public Actor $actor)
    {
    }
}
