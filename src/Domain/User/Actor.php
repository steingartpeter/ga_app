<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\Shared\ForbiddenException;

/** A műveletet kérő felhasználó. A munkamenetből épül fel, soha nem a kérés adataiból. */
final readonly class Actor
{
    /**
     * @param list<Permission> $permissions
     * @param list<int> $ownerIds a hozzárendelt tulajdonosok; stock.view_all mellett nem számít
     */
    public function __construct(
        public int $userId,
        private array $permissions,
        private array $ownerIds = [],
    ) {
    }

    public function can(Permission $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    /** Legalább az egyik jogosultság kell. */
    public function requireAny(Permission ...$permissions): void
    {
        if (!array_any($permissions, $this->can(...))) {
            throw new ForbiddenException();
        }
    }

    public function canSeeOwner(int $ownerId): bool
    {
        return $this->can(Permission::StockViewAll)
            || ($this->can(Permission::StockView) && in_array($ownerId, $this->ownerIds, true));
    }
}
