<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Core\Clock;
use App\Core\IpAddress;
use App\Core\TransactionManager;
use DateTimeImmutable;
use SensitiveParameter;

/**
 * A hibás próbálkozások korlátja (spec-03, 3.2).
 *
 * A próbálkozás a jelszó ellenőrzése ELŐTT, saját rövid tranzakcióban hibásként könyvelődik, a siker veszi vissza. Így
 * a sok egyszerre küldött kérés sem kap több ellenőrzést, és az ellenőrzés alatt nincs nyitott zár.
 *
 * Zárolási sorrend: előbb a users sora, utána a számláló sorai, növekvő lenyomat szerint.
 */
final readonly class LoginThrottle
{
    private const int WINDOW_SECONDS = 15 * 60;
    private const int USERNAME_LIMIT = 5;
    private const int ADDRESS_LIMIT = 30;

    public function __construct(
        private TransactionManager $transactions,
        private LoginAttemptRepository $attempts,
        private Clock $clock,
        #[SensitiveParameter] private string $hashKey,
    ) {
    }

    /** Elszámolja a próbálkozást, vagy a betelt korlátnál könyvelés nélkül elutasítja. */
    public function reserve(string $username, string $address): Reservation
    {
        $usernameHash = $this->hash('USERNAME', $username);
        $addressHash = $this->hash('ADDRESS', IpAddress::network($address));
        $types = [$usernameHash => 'USERNAME', $addressHash => 'ADDRESS'];
        ksort($types, SORT_STRING);

        return $this->transactions->run(function () use ($types, $usernameHash, $addressHash): Reservation {
            $rows = [];
            foreach ($types as $hash => $type) {
                $rows[$type] = $this->attempts->lockOrCreate($type, (string) $hash, $this->clock->now());
            }
            // Zárra várás után érvényes idő.
            $now = $this->clock->now();
            $nowMs = self::milliseconds($now);

            $name = $rows['USERNAME'];
            if ($name->lockedUntil !== null && $name->lockedUntil > $now) {
                throw self::tooMany($now, $name->lockedUntil);
            }
            $times = array_values(array_filter(
                $rows['ADDRESS']->failureTimes,
                static fn (int $time): bool => $time > $nowMs - self::WINDOW_SECONDS * 1000,
            ));
            if (count($times) >= self::ADDRESS_LIMIT) {
                throw new TooManyAttemptsException(
                    max(1, (int) ceil((min($times) - $nowMs) / 1000) + self::WINDOW_SECONDS),
                );
            }

            $expired = $name->lockedUntil !== null
                || $name->lastFailureAt <= $now->modify('-' . self::WINDOW_SECONDS . ' seconds');
            $count = ($expired ? 0 : $name->failedCount) + 1;
            $locks = $count >= self::USERNAME_LIMIT;
            $this->attempts->saveUsername(
                $usernameHash,
                $count,
                $now,
                $locks ? $now->modify('+' . self::WINDOW_SECONDS . ' seconds') : null,
            );
            $this->attempts->saveAddress($addressHash, [...$times, $nowMs], $now);

            return new Reservation($usernameHash, $addressHash, $nowMs, $locks, count($times) + 1 >= self::ADDRESS_LIMIT);
        });
    }

    /**
     * A helyes jelszó a név számlálóját nullázza, a címéből viszont csak a saját próbálkozását veszi vissza: különben egy
     * érvényes fiókkal a cím korlátja tetszés szerint nullázható lenne. A hívó tranzakciójában fut.
     */
    public function succeeded(Reservation $reservation): void
    {
        $hashes = [$reservation->usernameHash, $reservation->addressHash];
        sort($hashes, SORT_STRING);
        foreach ($hashes as $hash) {
            if ($hash === $reservation->usernameHash) {
                $this->attempts->delete($hash);
                continue;
            }
            $address = $this->attempts->lock($hash);
            $index = $address === null ? false : array_search($reservation->time, $address->failureTimes, true);
            if ($index !== false) {
                $times = $address->failureTimes;
                unset($times[$index]);
                $this->attempts->saveAddress($hash, array_values($times), $address->lastFailureAt);
            }
        }
    }

    /** Az admin feloldása vagy új ideiglenes jelszó. A hívó tranzakciójában fut. */
    public function unlock(string $username): void
    {
        $this->attempts->delete($this->hash('USERNAME', $username));
    }

    /** @param list<string> $usernames @return array<string, DateTimeImmutable> név → a zárolás vége, csak a zároltaknál */
    public function lockedUntil(array $usernames): array
    {
        $names = [];
        foreach ($usernames as $username) {
            $names[$this->hash('USERNAME', $username)] = $username;
        }
        $result = [];
        foreach ($this->attempts->locks(array_map(strval(...), array_keys($names)), $this->clock->now()) as $hash => $until) {
            $result[$names[$hash]] = $until;
        }

        return $result;
    }

    /** A hatástalanná vált sorok törlése. */
    public function removeOld(): void
    {
        $this->transactions->run(fn (): null => $this->attempts->deleteOlderThan(
            $this->clock->now()->modify('-1 day'),
        ));
    }

    private function hash(string $type, string $value): string
    {
        return hash_hmac('sha256', "{$type}:{$value}", $this->hashKey);
    }

    private static function tooMany(DateTimeImmutable $now, DateTimeImmutable $until): TooManyAttemptsException
    {
        return new TooManyAttemptsException(max(1, (int) ceil((self::milliseconds($until) - self::milliseconds($now)) / 1000)));
    }

    private static function milliseconds(DateTimeImmutable $time): int
    {
        return (int) $time->format('Uv');
    }
}
