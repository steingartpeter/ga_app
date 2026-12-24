<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Domain\Location\Location;
use App\Domain\Location\LocationAssignmentRepository;
use App\Domain\Location\LocationRepository;

/**
 * A készlet és a mozgásnapló együttes írása: készletváltozás naplósor nélkül itt sem lehetséges.
 * Kizárólag a StockMovementService használhatja, nyitott tranzakcióban, a sorok zárolása után.
 */
final readonly class StockLedger
{
    public function __construct(
        private StockRepository $stock,
        private OperationRepository $operations,
        private LocationRepository $locations,
        private LocationAssignmentRepository $assignments,
    ) {
    }

    /** Raktárba kerülő áru. @return int a stock_operations azonosítója */
    public function receive(Booking $booking, int $ownerId, int $itemId, Location $to, StockStatus $status): int
    {
        $operationId = $this->operation($booking, $ownerId, $itemId);
        $this->increase($booking, $operationId, $ownerId, $itemId, $to, $status, 0);

        return $operationId;
    }

    /**
     * Áthelyezés két hely között.
     *
     * @param int $releasedReservation ennyivel csökken a forrás foglalása
     * @param int $carriedReservation ennyivel nő a cél foglalása
     * @return int a stock_operations azonosítója
     */
    public function move(
        Booking $booking,
        StockRow $from,
        Location $to,
        StockStatus $toStatus,
        int $releasedReservation = 0,
        int $carriedReservation = 0,
    ): int {
        $operationId = $this->operation($booking, $from->ownerId, $from->itemId);
        $this->decrease($booking, $operationId, $from, $releasedReservation);
        $this->increase($booking, $operationId, $from->ownerId, $from->itemId, $to, $toStatus, $carriedReservation);

        return $operationId;
    }

    /** Raktárból végleg kikerülő áru. @return int a stock_operations azonosítója */
    public function remove(Booking $booking, StockRow $from): int
    {
        $operationId = $this->operation($booking, $from->ownerId, $from->itemId);
        $this->decrease($booking, $operationId, $from, 0);

        return $operationId;
    }

    /** A foglalás változása nem készletmozgás, ezért a naplóba nem kerül. */
    public function changeReservation(StockRow $row, int $difference): void
    {
        $this->stock->change($row->id, 0, $difference);
    }

    /**
     * Összerendelés nélküli helyen a nullás készletsor törlődik, és az üres hely elveszíti a tulajdonosát.
     * Összerendelt helyen a nullás sor és a tulajdonos megmarad.
     */
    public function tidyLocation(int $ownerId, int $itemId, int $locationId): void
    {
        if ($this->assignments->lockExistsForLocation($locationId)) {
            return;
        }
        $this->stock->deleteEmptyRows($ownerId, $itemId, $locationId);
        if (!$this->stock->lockExistsAtLocation($locationId)) {
            $this->locations->clearOwner($locationId);
        }
    }

    private function operation(Booking $booking, int $ownerId, int $itemId): int
    {
        return $this->operations->add(
            $booking->processedRequestId,
            $booking->type,
            $ownerId,
            $itemId,
            $booking->quantity,
            $booking->actor,
            $booking->note,
        );
    }

    private function decrease(Booking $booking, int $operationId, StockRow $from, int $releasedReservation): void
    {
        $this->stock->change($from->id, -$booking->quantity, -$releasedReservation);
        $this->operations->addMovement(
            $operationId,
            $booking->type,
            $from->ownerId,
            $from->itemId,
            $from->locationId,
            $from->status,
            -$booking->quantity,
        );
        $this->tidyLocation($from->ownerId, $from->itemId, $from->locationId);
    }

    private function increase(
        Booking $booking,
        int $operationId,
        int $ownerId,
        int $itemId,
        Location $to,
        StockStatus $status,
        int $reserved,
    ): void {
        $this->locations->claim($to->id, $ownerId);
        $this->stock->add($ownerId, $itemId, $to, $status, $booking->quantity, $reserved);
        $this->operations->addMovement(
            $operationId,
            $booking->type,
            $ownerId,
            $itemId,
            $to->id,
            $status,
            $booking->quantity,
        );
    }
}
