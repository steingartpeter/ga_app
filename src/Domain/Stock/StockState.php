<?php

declare(strict_types=1);

namespace App\Domain\Stock;

/** Amit a szabályoknak egy tárhelyről tudniuk kell; könyveléskor zárolva, lekérdezésnél zárolás nélkül olvasva. */
interface StockState
{
    /** A helyet bármilyen szerepben használó nyitott feladatok. @return array<int, TransferTask> azonosító szerint */
    public function openTasksAt(int $locationId): array;

    public function isAssigned(int $locationId): bool;

    /** Nullás készletsor is számít. */
    public function hasStockAt(int $locationId): bool;
}
