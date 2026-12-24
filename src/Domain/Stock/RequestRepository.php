<?php

declare(strict_types=1);

namespace App\Domain\Stock;

use App\Core\Repository;
use App\Domain\Shared\RequestId;

final class RequestRepository extends Repository
{
    /** Foglalt azonosítónál 1062-es hibát ad; párhuzamos kérésnél előbb megvárja a másik tranzakció végét. */
    public function claim(RequestId $requestId, int $userId, string $action, string $hash): int
    {
        return $this->insert(
            'INSERT INTO processed_requests (request_id, user_id, action, request_hash)
             VALUES (:request_id, :user_id, :action, :request_hash)',
            ['request_id' => $requestId->value, 'user_id' => $userId, 'action' => $action, 'request_hash' => $hash],
        );
    }

    public function saveResult(int $id, OperationResult $result): void
    {
        $this->execute(
            'UPDATE processed_requests SET response = :response WHERE id = :id',
            ['response' => json_encode($result->toArray(), JSON_THROW_ON_ERROR), 'id' => $id],
        );
    }

    /** @return array{user_id: int, action: string, request_hash: string, response: string|null}|null */
    public function find(RequestId $requestId): ?array
    {
        return $this->row(
            'SELECT user_id, action, request_hash, response FROM processed_requests WHERE request_id = :request_id',
            ['request_id' => $requestId->value],
        );
    }
}
