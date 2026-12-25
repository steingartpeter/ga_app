<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\Repository;

final class UnknownGoodsRepository extends Repository
{
    private const string SELECT = 'SELECT id, notice_id, owner_id, package_id, status FROM inbound_unknown_goods';

    public function add(Notice $notice, ?int $packageId, string $description, int $quantity, int $userId): int
    {
        return $this->insert(
            'INSERT INTO inbound_unknown_goods (notice_id, owner_id, package_id, description, quantity, reported_by)
             VALUES (:notice_id, :owner_id, :package_id, :description, :quantity, :reported_by)',
            [
                'notice_id' => $notice->id,
                'owner_id' => $notice->ownerId,
                'package_id' => $packageId,
                'description' => $description,
                'quantity' => $quantity,
                'reported_by' => $userId,
            ],
        );
    }

    public function find(int $id): ?UnknownGoods
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id', ['id' => $id]);

        return $row === null ? null : UnknownGoods::fromRow($row);
    }

    public function lock(int $id): ?UnknownGoods
    {
        $row = $this->row(self::SELECT . ' WHERE id = :id FOR UPDATE', ['id' => $id]);

        return $row === null ? null : UnknownGoods::fromRow($row);
    }

    public function resolve(int $id, int $userId, string $note): void
    {
        $this->execute(
            "UPDATE inbound_unknown_goods
             SET status = 'RESOLVED', resolved_by = :resolved_by, resolved_at = UTC_TIMESTAMP(3), resolution_note = :note
             WHERE id = :id",
            ['resolved_by' => $userId, 'note' => $note, 'id' => $id],
        );
    }

    /** A hívó az avizót már zárolta, új jelzés és lezárás csak annak zárja alatt születhet. */
    public function hasOpen(int $noticeId): bool
    {
        return $this->row(
            "SELECT id FROM inbound_unknown_goods WHERE notice_id = :notice_id AND status = 'OPEN' LIMIT 1",
            ['notice_id' => $noticeId],
        ) !== null;
    }
}
