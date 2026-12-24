<?php

declare(strict_types=1);

namespace App\Domain\Location;

use App\Core\Repository;

final class LocationRepository extends Repository
{
    private const string SELECT = 'SELECT id, barcode, type, status, owner_id FROM locations';

    public function find(int $id): ?Location
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id', ['id' => $id]);

        return $row === null ? null : Location::fromRow($row);
    }

    public function findByBarcode(string $barcode): ?Location
    {
        $row = $this->row(self::SELECT . ' WHERE barcode = :barcode', ['barcode' => $barcode]);

        return $row === null ? null : Location::fromRow($row);
    }

    public function lock(int $id): ?Location
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id FOR UPDATE', ['id' => $id]);

        return $row === null ? null : Location::fromRow($row);
    }

    /** Csak szabad helyet foglal el; más tulajdonos helyén a készlet idegen kulcsa állítja meg a műveletet. */
    public function claim(int $id, int $ownerId): void
    {
        $this->execute(
            'UPDATE locations SET owner_id = :owner_id WHERE id = :id AND owner_id IS NULL',
            ['owner_id' => $ownerId, 'id' => $id],
        );
    }

    public function clearOwner(int $id): void
    {
        $this->execute('UPDATE locations SET owner_id = NULL WHERE id = :id', ['id' => $id]);
    }
}
