<?php

declare(strict_types=1);

namespace App\Domain\Item;

use App\Core\Repository;

final class ItemRepository extends Repository
{
    private const string SELECT = 'SELECT id, owner_id, item_number, name, barcode, status FROM items';

    public function find(int $id): ?Item
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id', ['id' => $id]);

        return $row === null ? null : Item::fromRow($row);
    }

    public function lock(int $id): ?Item
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id FOR UPDATE', ['id' => $id]);

        return $row === null ? null : Item::fromRow($row);
    }

    /**
     * A szkennelt vagy beírt kód vonalkód vagy cikkszám is lehet.
     *
     * @return list<int> kettő, ha az egyik cikk vonalkódja egy másik cikkszáma
     */
    public function idsByCode(int $ownerId, string $code): array
    {
        return $this->ids(
            'SELECT id FROM items WHERE owner_id = :owner1 AND barcode = :code1
             UNION
             SELECT id FROM items WHERE owner_id = :owner2 AND item_number = :code2',
            ['owner1' => $ownerId, 'code1' => $code, 'owner2' => $ownerId, 'code2' => $code],
        );
    }

    public function add(int $ownerId, string $itemNumber, string $name, ?string $barcode): int
    {
        return $this->insert(
            'INSERT INTO items (owner_id, item_number, name, barcode) VALUES (:owner_id, :item_number, :name, :barcode)',
            ['owner_id' => $ownerId, 'item_number' => $itemNumber, 'name' => $name, 'barcode' => $barcode],
        );
    }

    public function updateStatus(int $id, ItemStatus $status): void
    {
        $this->execute('UPDATE items SET status = :status WHERE id = :id', ['status' => $status->value, 'id' => $id]);
    }
}
