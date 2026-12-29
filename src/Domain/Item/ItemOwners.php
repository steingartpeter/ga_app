<?php

declare(strict_types=1);

namespace App\Domain\Item;

use App\Domain\Tenant\OwnerRepository;
use App\Domain\User\Actor;
use App\Domain\User\Permission;

/** Az aktív tulajdonosok, akikhez a felhasználó cikket vehet fel; a választólistához. */
final readonly class ItemOwners
{
    public function __construct(private OwnerRepository $owners)
    {
    }

    /** @return list<array{id: int, code: string, name: string}> név szerint */
    public function all(Actor $actor): array
    {
        $actor->requireAny(Permission::ItemManage, Permission::ItemManageAll);

        return $this->owners->active($actor->itemOwnerIds());
    }
}
