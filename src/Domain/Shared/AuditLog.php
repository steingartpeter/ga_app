<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use App\Core\Repository;
use App\Domain\User\Actor;

final class AuditLog extends Repository
{
    /**
     * @param Actor|null $actor NULL: felhasználó nélküli rendszerfolyamat
     * @param int|null $ownerId NULL: tulajdonoshoz nem köthető rekord, például bejövő fájl
     * @param int|null $entityId NULL: nem létező rekordra vonatkozó kísérlet, például belépés ismeretlen névvel
     * @param array<string, mixed>|null $old
     * @param array<string, mixed>|null $new
     */
    public function record(
        ?Actor $actor,
        ?int $ownerId,
        string $action,
        string $entityType,
        ?int $entityId,
        ?RequestId $requestId = null,
        ?array $old = null,
        ?array $new = null,
    ): void {
        $this->execute(
            'INSERT INTO audit_log (user_id, owner_id, action, entity_type, entity_id, request_id, old_values, new_values)
             VALUES (:user_id, :owner_id, :action, :entity_type, :entity_id, :request_id, :old_values, :new_values)',
            [
                'user_id' => $actor?->userId,
                'owner_id' => $ownerId,
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'request_id' => $requestId?->value,
                'old_values' => $old === null ? null : self::json($old),
                'new_values' => $new === null ? null : self::json($new),
            ],
        );
    }

    /** @param array<string, mixed> $values */
    private static function json(array $values): string
    {
        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
