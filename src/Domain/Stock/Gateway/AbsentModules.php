<?php

declare(strict_types=1);

namespace App\Domain\Stock\Gateway;

use App\Domain\Stock\Reference;

/**
 * A még el nem készült modulok helyettesítője: nincs szedés, rendelés és leltár, ezért
 * egyik sem akadály, és nincs mit értesíteni. A beérkeztetés csatlakozási pontja elkészült: a
 * StockServices::create() InboundGateway paramétereként az InboundServices::stockGateway() eredményét kell átadni.
 *
 * Korlátai, amíg az adott modul el nem készül:
 * - a foglalás oldása nem ellenőrzi, hogy az adott rendelés foglalta-e a mennyiséget;
 * - a kivezetés és a felbontás csak a készletet, a jelzéseket, a feladatokat és a tárhely
 *   COUNTING állapotát vizsgálja.
 *
 * Szándékosan nem alapértelmezett paraméter sehol: a bekötésnél kell kimondani a használatát.
 */
final class AbsentModules implements PickingGateway, OrderGateway, InventoryGateway
{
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
    }

    public function hasOpenOrder(int $ownerId, int $itemId): bool
    {
        return false;
    }

    public function reserved(int $ownerId, Reference $order, array $lines): void
    {
    }

    public function released(int $ownerId, Reference $order, array $lines): void
    {
    }

    public function hasOpenCount(int $ownerId, int $itemId, ?int $locationId): bool
    {
        return false;
    }
}
