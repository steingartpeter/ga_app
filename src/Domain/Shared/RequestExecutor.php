<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use App\Core\TransactionManager;
use App\Domain\User\Actor;
use LogicException;
use PDOException;

/**
 * Egy felhasználói művelet egyetlen tranzakcióban, kérésenként egyszer végrehajtva.
 *
 * Ismételt request_id: a tranzakció első utasítása lefoglalja az azonosítót.
 * - Lezárult eredeti kérésnél az ismétlés a tárolt eredményt adja, új könyvelés nélkül.
 * - Két egyidejű kérésnél a második az egyedi kulcson megvárja az elsőt. Ha az véglegesít, a
 *   második annak eredményét adja vissza; ha visszagördül, a második hajtódik végre.
 *   Ha a várakozás túllépi a korlátot, három próbálkozás után BUSY_TRY_AGAIN a válasz.
 * - Más felhasználó, művelet vagy tartalom ugyanazzal az azonosítóval: REQUEST_ID_REUSED.
 * - A hibával végződő kérés nem foglal azonosítót, változatlanul megismételhető.
 */
final readonly class RequestExecutor
{
    private const string CANCEL = 'request.cancel';

    public function __construct(private TransactionManager $transactions, private RequestRepository $requests)
    {
    }

    /**
     * @param array<int, mixed> $payload a kérés tartalma; ebből készül az ismétlést ellenőrző lenyomat
     * @param callable(int): array<string, mixed> $work a processed_requests azonosítóját kapja
     * @return array<string, mixed> a művelet JSON-ban tárolható eredménye
     */
    public function run(Actor $actor, RequestId $requestId, string $action, array $payload, callable $work): array
    {
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        try {
            return $this->transactions->run(
                function () use ($actor, $requestId, $action, $hash, $work): array {
                    $request = $this->claim($actor, $requestId, $action, $hash);
                    $result = $work($request);
                    $this->requests->saveResult($request, $result);

                    return $result;
                },
            );
        } catch (DuplicateRequest) {
            return $this->originalResult($actor, $requestId, $action, $hash);
        }
    }

    /**
     * Függő kérés végleges visszavonása: lefoglalja az azonosítót, ezért a késve megérkező eredeti kérés is
     * REQUEST_ID_REUSED választ kap, és nem könyvel. A még futó eredeti kérést megvárja. Ismételhető.
     *
     * @return bool igaz: az eredeti művelet már rögzült, a visszavonás semmit nem változtatott
     */
    public function cancel(Actor $actor, RequestId $requestId): bool
    {
        try {
            $this->transactions->run(function () use ($actor, $requestId): void {
                $hash = hash('sha256', self::CANCEL);
                $this->requests->saveResult(
                    $this->claim($actor, $requestId, self::CANCEL, $hash),
                    ['cancelled' => true],
                );
            });

            return false;
        } catch (DuplicateRequest) {
            $original = $this->requests->find($requestId)
                ?? throw new LogicException('A feldolgozott kérés hiányzik.');
            if ($original['user_id'] !== $actor->userId) {
                throw self::reused();
            }

            return $original['action'] !== self::CANCEL;
        }
    }

    private function claim(Actor $actor, RequestId $requestId, string $action, string $hash): int
    {
        try {
            return $this->requests->claim($requestId, $actor->userId, $action, $hash);
        } catch (PDOException $e) {
            throw ($e->errorInfo[1] ?? null) === 1062 ? new DuplicateRequest(previous: $e) : $e;
        }
    }

    /** @return array<string, mixed> */
    private function originalResult(Actor $actor, RequestId $requestId, string $action, string $hash): array
    {
        $original = $this->requests->find($requestId);
        if ($original === null || $original['response'] === null) {
            throw new LogicException('A feldolgozott kérés eredménye hiányzik.');
        }
        if ($original['user_id'] !== $actor->userId
            || $original['action'] !== $action
            || !hash_equals($original['request_hash'], $hash)
        ) {
            throw self::reused();
        }

        return json_decode($original['response'], true, flags: JSON_THROW_ON_ERROR);
    }

    private static function reused(): ConflictException
    {
        return new ConflictException(
            ErrorCode::RequestIdReused,
            'Ezt a kérésazonosítót már egy másik kérés használta. Indítsa újra a műveletet.',
        );
    }
}
