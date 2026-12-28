<?php

declare(strict_types=1);

namespace App\Domain\Stock\Gateway;

/** A komissiózási modul valósítja meg. Minden hívás a készletművelet nyitott tranzakciójában fut. */
interface PickingGateway
{
    /**
     * Van-e megkezdett, be nem fejezett szedés a cikkre ezen a helyen. Az akadályokat megjelenítő lekérdezés is hívja,
     * tranzakció nélkül, ezért nem írhat és nem zárolhat; könyveléskor a cikk zárja teszi véglegessé.
     */
    public function hasStartedPick(int $ownerId, int $itemId, int $locationId): bool;

    /** Van-e bármilyen le nem zárt szedési feladat a cikkre. */
    public function hasOpenPick(int $ownerId, int $itemId): bool;

    /** Az áthelyezés igazolásakor a meg nem kezdett szedési feladatokat az új helyre irányítja. */
    public function redirectPendingPicks(int $ownerId, int $itemId, int $fromLocationId, int $toLocationId): void;
}
