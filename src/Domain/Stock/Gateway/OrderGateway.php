<?php

declare(strict_types=1);

namespace App\Domain\Stock\Gateway;

use App\Domain\Stock\Reference;
use App\Domain\Stock\ReservationLine;

/**
 * A rendelési modul valósítja meg. Minden hívás a készletművelet nyitott tranzakciójában fut;
 * a dobott kivétel a foglalást is visszagörgeti.
 */
interface OrderGateway
{
    /** Van-e le nem zárt rendelés, amely a cikket tartalmazza. */
    public function hasOpenOrder(int $ownerId, int $itemId): bool;

    /**
     * A rendelési tételek foglalt mennyiségének és állapotának vezetése.
     *
     * @param list<ReservationLine> $lines
     */
    public function reserved(int $ownerId, Reference $order, array $lines): void;

    /**
     * Elutasítja, ha a rendelés nem foglalt ennyit: a készletsor csak az összes rendelés együttes
     * foglalását ismeri.
     *
     * @param list<ReservationLine> $lines
     */
    public function released(int $ownerId, Reference $order, array $lines): void;
}
