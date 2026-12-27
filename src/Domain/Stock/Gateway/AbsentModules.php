<?php

declare(strict_types=1);

namespace App\Domain\Stock\Gateway;

use App\Domain\Stock\Reference;
use LogicException;

/**
 * A még nem létező szedési, rendelési és leltármodul megvalósítása: ezekből nincs nyitott tétel, ezért egyik sem akadály.
 * Ahol a hívásnak könyvelnie kellene valamit, ott kivételt dob, amely a készletműveletet is visszagörgeti: így foglalás
 * nem készülhet úgy, hogy a rendelése nem tud róla. A kész modul a bekötésnél lép a helyébe (WarehouseServices).
 *
 * Amíg a leltármodul nem készül el, a kivezetés és a felbontás csak a tárhely COUNTING állapotát vizsgálja.
 *
 * Szándékosan nem alapértelmezett paraméter sehol: a bekötésnél kell kimondani a használatát.
 */
final class AbsentModules implements PickingGateway, OrderGateway, InventoryGateway
{
    private const string NO_ORDERS = 'A rendelési modul még nem létezik, ezért készlet nem foglalható és foglalás nem oldható fel.';

    public function hasStartedPick(int $ownerId, int $itemId, int $locationId): bool
    {
        return false;
    }

    public function hasOpenPick(int $ownerId, int $itemId): bool
    {
        return false;
    }

    public function redirectPendingPicks(int $ownerId, int $itemId, int $fromLocationId, int $toLocationId): void
    {
        // Szedési feladat nem létezik, így nincs mit átirányítani; kivétel itt minden áthelyezést megakasztana.
    }

    public function hasOpenOrder(int $ownerId, int $itemId): bool
    {
        return false;
    }

    public function reserved(int $ownerId, Reference $order, array $lines): void
    {
        throw new LogicException(self::NO_ORDERS);
    }

    public function released(int $ownerId, Reference $order, array $lines): void
    {
        throw new LogicException(self::NO_ORDERS);
    }

    public function hasOpenCount(int $ownerId, int $itemId, ?int $locationId): bool
    {
        return false;
    }
}
