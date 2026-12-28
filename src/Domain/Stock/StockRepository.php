<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Core\Repository;
use App\Domain\Location\Location;
use LogicException;

/** Az író metódusokat kizárólag a StockLedger hívhatja, azt pedig csak a StockMovementService. */
final class StockRepository extends Repository
{
    private const string SELECT = 'SELECT id, owner_id, item_id, location_id, stock_status, quantity, reserved_quantity
        FROM stock';

    /** @return list<int> */
    public function idsForItem(int $ownerId, int $itemId): array
    {
        return $this->ids(
            'SELECT id FROM stock WHERE owner_id = :owner_id AND item_id = :item_id',
            ['owner_id' => $ownerId, 'item_id' => $itemId],
        );
    }

    /** @return list<int> */
    public function idsAtLocation(int $ownerId, int $itemId, int $locationId): array
    {
        return $this->ids(
            'SELECT id FROM stock WHERE owner_id = :owner_id AND item_id = :item_id AND location_id = :location_id',
            ['owner_id' => $ownerId, 'item_id' => $itemId, 'location_id' => $locationId],
        );
    }

    public function lock(int $id): ?StockRow
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id FOR UPDATE', ['id' => $id]);

        return $row === null ? null : StockRow::fromRow($row);
    }

    public function lockByKey(int $ownerId, int $itemId, int $locationId, StockStatus $status): ?StockRow
    {
        $row = $this->row(
            self::SELECT . ' WHERE owner_id = :owner_id AND item_id = :item_id AND location_id = :location_id
                AND hu_key = 0 AND stock_status = :stock_status FOR UPDATE',
            [
                'owner_id' => $ownerId,
                'item_id' => $itemId,
                'location_id' => $locationId,
                'stock_status' => $status->value,
            ],
        );

        return $row === null ? null : StockRow::fromRow($row);
    }

    /** Zárolás nélkül, csak megjelenítéshez. */
    public function findByKey(int $ownerId, int $itemId, int $locationId, StockStatus $status): ?StockRow
    {
        $row = $this->row(
            self::SELECT . ' WHERE owner_id = :owner_id AND item_id = :item_id AND location_id = :location_id
                AND hu_key = 0 AND stock_status = :stock_status',
            [
                'owner_id' => $ownerId,
                'item_id' => $itemId,
                'location_id' => $locationId,
                'stock_status' => $status->value,
            ],
        );

        return $row === null ? null : StockRow::fromRow($row);
    }

    /** Zárolás nélkül, csak megjelenítéshez; nullás sor is számít. */
    public function existsAtLocation(int $locationId): bool
    {
        return $this->ids(
            'SELECT id FROM stock WHERE location_id = :location_id LIMIT 1',
            ['location_id' => $locationId],
        ) !== [];
    }

    /** Nullás sor is számít. A hívó már zárolta a tárhelyet. */
    public function lockExistsAtLocation(int $locationId): bool
    {
        return $this->row(
            'SELECT id FROM stock FORCE INDEX (ix_stock_location) WHERE location_id = :location_id LIMIT 1 FOR SHARE',
            ['location_id' => $locationId],
        ) !== null;
    }

    /**
     * Más cikk készlete a helyen; a nullás sor nem számít. Zárolás nélkül olvas: a hívó a tárhelyet már zárolta, és
     * készletsort csak annak zárja alatt lehet írni. A cikk zárolása után újabb készletsor zárolása a kötelező sorrendet
     * sértené.
     */
    public function otherItemIdAt(int $locationId, int $itemId): ?int
    {
        return $this->ids(
            'SELECT item_id FROM stock WHERE location_id = :location_id AND item_id <> :item_id AND quantity > 0
             ORDER BY item_id LIMIT 1',
            ['location_id' => $locationId, 'item_id' => $itemId],
        )[0] ?? null;
    }

    /** Még nem létező célsort a FOR UPDATE nem zárolna, ezért a hozzáadás egyetlen utasítás. */
    public function add(
        int $ownerId,
        int $itemId,
        Location $location,
        StockStatus $status,
        int $quantity,
        int $reserved,
    ): void {
        $this->execute(
            'INSERT INTO stock (owner_id, item_id, location_id, location_type, stock_status, quantity, reserved_quantity)
             VALUES (:owner_id, :item_id, :location_id, :location_type, :stock_status, :quantity, :reserved_quantity)
             AS added
             ON DUPLICATE KEY UPDATE
                 quantity = stock.quantity + added.quantity,
                 reserved_quantity = stock.reserved_quantity + added.reserved_quantity',
            [
                'owner_id' => $ownerId,
                'item_id' => $itemId,
                'location_id' => $location->id,
                'location_type' => $location->type->value,
                'stock_status' => $status->value,
                'quantity' => $quantity,
                'reserved_quantity' => $reserved,
            ],
        );
    }

    /** Előjeles változás; a határokat a táblafeltételek is ellenőrzik. */
    public function change(int $id, int $quantity, int $reserved): void
    {
        $changed = $this->execute(
            'UPDATE stock SET quantity = quantity + :quantity, reserved_quantity = reserved_quantity + :reserved
             WHERE id = :id',
            ['quantity' => $quantity, 'reserved' => $reserved, 'id' => $id],
        )->rowCount();
        if ($changed !== 1) {
            throw new LogicException("A(z) {$id} készletsor nem módosítható.");
        }
    }

    public function deleteEmptyRows(int $ownerId, int $itemId, int $locationId): void
    {
        $this->execute(
            'DELETE FROM stock WHERE owner_id = :owner_id AND item_id = :item_id AND location_id = :location_id
                AND quantity = 0',
            ['owner_id' => $ownerId, 'item_id' => $itemId, 'location_id' => $locationId],
        );
    }
}
