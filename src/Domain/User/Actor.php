<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\Shared\ForbiddenException;

/** A műveletet kérő felhasználó. A munkamenetből épül fel, soha nem a kérés adataiból. */
final readonly class Actor
{
    /**
     * @param list<Permission> $permissions
     * @param list<int> $ownerIds a hozzárendelt tulajdonosok; stock.view_all mellett az olvasást nem szűkíti
     */
    public function __construct(
        public int $userId,
        private array $permissions,
        private array $ownerIds = [],
        /** A jogok kiolvasásakor érvényes users.security_version; NULL a munkameneten kívül létrejött példánynál. */
        public ?int $securityVersion = null,
    ) {
    }

    public function can(Permission $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    /** Bármelyik elég; üres listánál hamis. */
    public function canAny(Permission ...$permissions): bool
    {
        return array_any($permissions, $this->can(...));
    }

    /** Legalább az egyik jogosultság kell. */
    public function requireAny(Permission ...$permissions): void
    {
        if (!$this->canAny(...$permissions)) {
            throw new ForbiddenException();
        }
    }

    public function canSeeOwner(int $ownerId): bool
    {
        return $this->can(Permission::StockViewAll)
            || ($this->can(Permission::StockView) && in_array($ownerId, $this->ownerIds, true));
    }

    /** Az olvasható tulajdonosok, listák szűréséhez. NULL: mindegyik; üres: egyik sem. @return list<int>|null */
    public function visibleOwnerIds(): ?array
    {
        return match (true) {
            $this->can(Permission::StockViewAll) => null,
            $this->can(Permission::StockView) => $this->ownerIds,
            default => [],
        };
    }

    /** Az item.manage csak a hozzárendelt tulajdonosokra szól, akkor is, ha a felhasználó mindenkiét olvashatja. */
    public function canManageItemsOf(int $ownerId): bool
    {
        $ownerIds = $this->itemOwnerIds();

        return $ownerIds === null || in_array($ownerId, $ownerIds, true);
    }

    /** Akiknek a cikkeit kezelheti. NULL: mindegyik; üres: egyik sem. @return list<int>|null */
    public function itemOwnerIds(): ?array
    {
        return match (true) {
            $this->can(Permission::ItemManageAll) => null,
            $this->can(Permission::ItemManage) => $this->ownerIds,
            default => [],
        };
    }
}
