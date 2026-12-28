<?php

declare(strict_types=1);

namespace App\Domain\Item;

use App\Core\Repository;
use PDO;

final class ItemRepository extends Repository
{
    private const string SELECT = 'SELECT id, owner_id, item_number, name, barcode, status,
            length_mm, width_mm, height_mm, weight_g
        FROM items';

    public function find(int $id): ?Item
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id', ['id' => $id]);

        return $row === null ? null : Item::fromRow($row);
    }

    /** Zárolás nélkül, csak megjelenítéshez. @param list<int> $ids @return array<int, Item> azonosító szerint */
    public function findAll(array $ids): array
    {
        [$list, $parameters] = self::inList('id', $ids);
        $items = [];
        foreach ($this->execute(self::SELECT . " WHERE id IN ({$list})", $parameters)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[(int) $row['id']] = Item::fromRow($row);
        }

        return $items;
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

    /** Csak cikkszám szerint; a vonalkód itt nem számít. */
    public function findIdByNumber(int $ownerId, string $itemNumber): ?int
    {
        return $this->ids(
            'SELECT id FROM items WHERE owner_id = :owner_id AND item_number = :item_number',
            ['owner_id' => $ownerId, 'item_number' => $itemNumber],
        )[0] ?? null;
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

    public function updateDimensions(int $id, ItemDimensions $dimensions): void
    {
        $this->execute(
            'UPDATE items SET length_mm = :length_mm, width_mm = :width_mm, height_mm = :height_mm, weight_g = :weight_g
             WHERE id = :id',
            [...$dimensions->toArray(), 'id' => $id],
        );
    }
}
