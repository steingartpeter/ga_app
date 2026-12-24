<?php

declare(strict_types=1);

namespace App\Domain\Tenant;

use App\Core\Repository;

final class OwnerRepository extends Repository
{
    /** Megosztott zárral olvas, hogy a tulajdonos a tranzakció végéig ne válhasson inaktívvá. NULL: nem létezik. */
    public function lockIsActive(int $id): ?bool
    {
        $row = $this->row('SELECT status FROM owners WHERE id = :id FOR SHARE', ['id' => $id]);

        return $row === null ? null : $row['status'] === 'ACTIVE';
    }
}
