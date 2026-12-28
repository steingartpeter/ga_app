<?php

declare(strict_types=1);

namespace App\Domain\Location;

use App\Core\Repository;
use PDO;

final class LocationAssignmentRepository extends Repository
{
    private const string SELECT = 'SELECT id, owner_id, item_id, location_id FROM location_assignments';

    public function findForItem(int $ownerId, int $itemId): ?LocationAssignment
    {
        $row = $this->row(
            self::SELECT . ' WHERE owner_id = :owner_id AND item_id = :item_id',
            ['owner_id' => $ownerId, 'item_id' => $itemId],
        );

        return $row === null ? null : LocationAssignment::fromRow($row);
    }

    public function lockForItem(int $ownerId, int $itemId): ?LocationAssignment
    {
        $row = $this->row(
            self::SELECT . ' WHERE owner_id = :owner_id AND item_id = :item_id FOR UPDATE',
            ['owner_id' => $ownerId, 'item_id' => $itemId],
        );

        return $row === null ? null : LocationAssignment::fromRow($row);
    }

    /** @param list<int> $itemIds @return list<LocationAssignment> */
    public function findForItems(array $itemIds): array
    {
        [$list, $parameters] = self::inList('item', $itemIds);

        return array_map(
            LocationAssignment::fromRow(...),
            $this->execute(
                // Az egyedi kulcs a tulajdonossal kezdődik, ezért a cikkeken át érhető el.
                "SELECT a.id, a.owner_id, a.item_id, a.location_id FROM items i
                 JOIN location_assignments a ON a.owner_id = i.owner_id AND a.item_id = i.id
                 WHERE i.id IN ({$list})",
                $parameters,
            )->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    /** Zárolás nélkül, csak megjelenítéshez. */
    public function existsForLocation(int $locationId): bool
    {
        return $this->ids(
            'SELECT id FROM location_assignments WHERE location_id = :location_id',
            ['location_id' => $locationId],
        ) !== [];
    }

    /** A hívó már zárolta a tárhelyet, ezért az összerendelése nem változhat. */
    public function lockExistsForLocation(int $locationId): bool
    {
        return $this->row(
            'SELECT id FROM location_assignments WHERE location_id = :location_id FOR UPDATE',
            ['location_id' => $locationId],
        ) !== null;
    }

    public function add(int $ownerId, int $itemId, int $locationId, int $userId): int
    {
        return $this->insert(
            'INSERT INTO location_assignments (owner_id, item_id, location_id, created_by)
             VALUES (:owner_id, :item_id, :location_id, :created_by)',
            ['owner_id' => $ownerId, 'item_id' => $itemId, 'location_id' => $locationId, 'created_by' => $userId],
        );
    }

    public function move(int $id, int $locationId): void
    {
        $this->execute(
            'UPDATE location_assignments SET location_id = :location_id WHERE id = :id',
            ['location_id' => $locationId, 'id' => $id],
        );
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM location_assignments WHERE id = :id', ['id' => $id]);
    }
}
