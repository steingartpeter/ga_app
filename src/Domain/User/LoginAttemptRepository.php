<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Core\Repository;
use App\Core\UtcTime;
use DateTimeImmutable;
use PDO;

final class LoginAttemptRepository extends Repository
{
    /** Hiányzó sornál létrehozza a nullás számlálót, így az első egyidejű próbálkozások is egymásra várnak. */
    public function lockOrCreate(string $keyType, string $keyHash, DateTimeImmutable $now): LoginAttempt
    {
        $this->execute(
            'INSERT INTO login_attempts (key_type, key_hash, last_failure_at) VALUES (:key_type, :key_hash, :now)
             ON DUPLICATE KEY UPDATE key_type = key_type',
            ['key_type' => $keyType, 'key_hash' => $keyHash, 'now' => UtcTime::toDatabase($now)],
        );

        return $this->lock($keyHash);
    }

    public function lock(string $keyHash): ?LoginAttempt
    {
        $row = $this->row(
            'SELECT failed_count, failure_times, last_failure_at, locked_until FROM login_attempts
             WHERE key_hash = :key_hash FOR UPDATE',
            ['key_hash' => $keyHash],
        );

        return $row === null ? null : new LoginAttempt(
            $row['failed_count'],
            $row['failure_times'] === null ? [] : json_decode($row['failure_times'], true, flags: JSON_THROW_ON_ERROR),
            UtcTime::fromDatabase($row['last_failure_at']),
            UtcTime::fromDatabase($row['locked_until']),
        );
    }

    public function saveUsername(
        string $keyHash,
        int $failedCount,
        DateTimeImmutable $lastFailureAt,
        ?DateTimeImmutable $lockedUntil,
    ): void {
        $this->execute(
            'UPDATE login_attempts SET failed_count = :failed_count, last_failure_at = :last_failure_at,
                 locked_until = :locked_until WHERE key_hash = :key_hash',
            [
                'failed_count' => $failedCount,
                'last_failure_at' => UtcTime::toDatabase($lastFailureAt),
                'locked_until' => $lockedUntil === null ? null : UtcTime::toDatabase($lockedUntil),
                'key_hash' => $keyHash,
            ],
        );
    }

    /** @param list<int> $failureTimes */
    public function saveAddress(string $keyHash, array $failureTimes, DateTimeImmutable $lastFailureAt): void
    {
        $this->execute(
            'UPDATE login_attempts SET failed_count = :failed_count, failure_times = :failure_times,
                 last_failure_at = :last_failure_at WHERE key_hash = :key_hash',
            [
                'failed_count' => count($failureTimes),
                'failure_times' => json_encode($failureTimes, JSON_THROW_ON_ERROR),
                'last_failure_at' => UtcTime::toDatabase($lastFailureAt),
                'key_hash' => $keyHash,
            ],
        );
    }

    public function delete(string $keyHash): void
    {
        $this->execute('DELETE FROM login_attempts WHERE key_hash = :key_hash', ['key_hash' => $keyHash]);
    }

    /** Egy adag régi sor törlése; amit éppen más kérés használ, azt kihagyja, ezért soha nem vár. */
    public function deleteOlderThan(DateTimeImmutable $time): void
    {
        $ids = $this->ids(
            'SELECT id FROM login_attempts WHERE last_failure_at < :time ORDER BY last_failure_at LIMIT 100
             FOR UPDATE SKIP LOCKED',
            ['time' => UtcTime::toDatabase($time)],
        );
        foreach ($ids as $id) {
            $this->execute('DELETE FROM login_attempts WHERE id = :id', ['id' => $id]);
        }
    }

    /** @param list<string> $keyHashes @return array<string, DateTimeImmutable> a még érvényes zárolások vége */
    public function locks(array $keyHashes, DateTimeImmutable $now): array
    {
        if ($keyHashes === []) {
            return [];
        }
        $parameters = ['now' => UtcTime::toDatabase($now)];
        foreach (array_values($keyHashes) as $index => $hash) {
            $parameters["hash{$index}"] = $hash;
        }
        $in = ':' . implode(', :', array_slice(array_keys($parameters), 1));
        $rows = $this->execute(
            "SELECT key_hash, locked_until FROM login_attempts WHERE locked_until > :now AND key_hash IN ({$in})",
            $parameters,
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        return array_map(UtcTime::fromDatabase(...), $rows);
    }
}
