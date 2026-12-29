<?php

declare(strict_types=1);

namespace App\Domain\Tenant;

use App\Core\Repository;
use PDO;

final class OwnerRepository extends Repository
{
    /** Megosztott zárral olvas, hogy a tulajdonos a tranzakció végéig ne válhasson inaktívvá. NULL: nem létezik. */
    public function lockIsActive(int $id): ?bool
    {
        $row = $this->row('SELECT status FROM owners WHERE id = :id FOR SHARE', ['id' => $id]);

        return $row === null ? null : $row['status'] === 'ACTIVE';
    }

    /** @param list<int>|null $ids NULL: mindegyik @return list<array{id: int, code: string, name: string}> név szerint */
    public function active(?array $ids): array
    {
        [$list, $parameters] = self::inList('id', $ids ?? []);
        $filter = $ids === null ? '' : " AND id IN ({$list})";

        return $this->execute(
            "SELECT id, code, name FROM owners WHERE status = 'ACTIVE'{$filter} ORDER BY name, id",
            $parameters,
        )->fetchAll(PDO::FETCH_ASSOC);
    }
}
